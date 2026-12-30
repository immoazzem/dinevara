<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Inventory\Models\BranchIngredientReorderPoint;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\ModifierRecipeEffect;
use App\Modules\Inventory\Models\RecipeVersion;
use App\Modules\Inventory\Models\RecipeVersionLine;
use App\Modules\Inventory\Models\StockAlert;
use App\Modules\Inventory\Models\StockAllocation;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountLine;
use App\Modules\Inventory\Models\StockDeduction;
use App\Modules\Inventory\Models\StockIdempotencyKey;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockShortage;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Models\StockTransferAllocation;
use App\Modules\Inventory\Models\StockTransferLine;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Purchasing\Models\GoodsReceipt;
use App\Modules\Purchasing\Models\GoodsReceiptLine;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\PurchasePriceHistory;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierCreditLedgerEntry;
use App\Modules\Purchasing\Models\SupplierReturn;
use App\Modules\Tenancy\Models\TenantSetting;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use App\Support\OutboxRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Phase 3 P3-02a stock engine (docs/PHASE-3-PLAN.md sections
 * 1, 3, 4.1, 4.2): manual/opening batch receipt and the
 * exactly-once FEFO deduction posted atomically with the
 * served transition. P3-02b adds waste/spoilage recording,
 * expiry write-off/sweep and shortage resolution (plan
 * 4.1-4.3). P3-02c adds stateful low-stock alerts (plan 4.3),
 * evaluated inside every availability-changing transaction
 * and delivered via the outbox. P3-02d adds stock counts
 * (plan 4.4). P3-02e adds branch transfers (plan 4.5).
 * P3-03a adds suppliers, purchase orders and partial goods
 * receipts with damaged-goods supplier credit (plan 5).
 * P3-03b adds supplier returns (physical/consumed split) and
 * credit application/reversal ledger entries.
 * No UI yet — later slices.
 *
 * Permission choice for receipt: creating valued stock is a
 * purchasing receipt, so it requires
 * `purchasing.receipts.record` (owner/manager; cashier is
 * config-gated default-off in plan 10.4). It deliberately does
 * NOT use `inventory.movements.record` — that ability is waste/
 * spoilage recording for cashier/kitchen, and letting it mint
 * stock would be a fraud hole. `inventory.recipes.manage` has
 * the same roles today but the wrong meaning.
 */
class StockActions
{
    /**
     * Bound on expiry-sweep passes per branch per call. A pass
     * normally marks everything due; extra passes only catch
     * batches expiring after the snapshot while the sweep waits
     * on locks. The bound keeps a continuous stream of new
     * expiries in one branch from starving later branches in
     * the hourly run — the remainder waits for the next sweep.
     * Allocation and availability exclude expired batches
     * regardless, so deferral only delays status marking and
     * any sweep-opened alert, never safety.
     */
    public const MAX_EXPIRY_SWEEP_PASSES_PER_BRANCH = 10;

    public function __construct(private readonly OutboxRecorder $outbox) {}

    /**
     * Record a manual/opening batch and its receipt movement.
     * Idempotent per tenant-scoped key: same key + same payload
     * returns the original batch, same key + different payload
     * is a conflict and changes nothing (plan 10.5).
     *
     * @param  array{quantity_milli: int, batch_value_paisa: int, source_type?: string, idempotency_key: string, expiry_date?: string|null, expires_at?: string|null, received_at?: string|null, reason?: string|null}  $attrs
     */
    public function receiveBatch(TenantMembership $actor, Branch $branch, Ingredient $ingredient, array $attrs): StockBatch
    {
        if ($actor->tenant_id !== $branch->tenant_id
            || ($actor->branch_id !== null && (int) $actor->branch_id !== (int) $branch->id)
            || ! RolePermissions::allows($actor, 'purchasing.receipts.record')) {
            throw new AuthorizationException('You cannot record stock receipts for this branch.');
        }
        if ($ingredient->tenant_id !== $branch->tenant_id) {
            throw ValidationException::withMessages(['ingredient' => 'Ingredient belongs to another restaurant.']);
        }

        $quantityMilli = (int) $attrs['quantity_milli'];
        $valuePaisa = (int) $attrs['batch_value_paisa'];
        $sourceType = $attrs['source_type'] ?? 'manual';
        $reason = $attrs['reason'] ?? $sourceType;

        $tz = $this->branchTimezone($branch);
        $expiryDate = $attrs['expiry_date'] ?? null;
        if ($expiryDate !== null && CarbonImmutable::createFromFormat('Y-m-d', $expiryDate)?->format('Y-m-d') !== $expiryDate) {
            throw ValidationException::withMessages(['expiry_date' => 'Expiry date must be a valid Y-m-d date.']);
        }
        // Instants are normalised to UTC before storage and
        // hashing: the timestamp columns are naive, so storing
        // an offset timestamp as-is would shift the instant by
        // its offset (app timezone is UTC).
        $expiresAt = isset($attrs['expires_at'])
            ? CarbonImmutable::parse($attrs['expires_at'])->setTimezone('UTC')
            : null;
        if ($expiresAt !== null && $expiryDate === null) {
            // Normalise so FEFO ordering has one calendar key;
            // exclusion still checks the exact instant.
            $expiryDate = $expiresAt->setTimezone($tz)->toDateString();
        }
        $receivedAt = isset($attrs['received_at'])
            ? CarbonImmutable::parse($attrs['received_at'])->setTimezone('UTC')
            : CarbonImmutable::now('UTC');

        $payloadHash = hash('sha256', json_encode([
            $branch->id, $ingredient->id, $quantityMilli, $valuePaisa, $sourceType,
            $expiryDate, $expiresAt?->toIso8601String(), $reason,
            // received_at only when caller-supplied: a retry that
            // omits it must still match the original payload.
            isset($attrs['received_at']) ? $receivedAt->toIso8601String() : null,
        ], JSON_THROW_ON_ERROR));

        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        // Replay before state validation: an exact retry must
        // return the original batch even after it has expired
        // or the ingredient was deactivated (plan 10.5). The
        // registry check also rejects a key another stock
        // action already claimed (cross-action reuse).
        $this->assertIdempotencyKeyMatches($branch->tenant_id, $attrs['idempotency_key'], 'receipt', $payloadHash);
        // A replay still enters the gated transaction below:
        // expiry may have crossed the reorder point since the
        // original receipt, and that crossing is evaluated
        // there even though no new stock arrives.
        $isReplay = $this->batchByIdempotencyKey($branch->tenant_id, $attrs['idempotency_key']) !== null;

        if (! $isReplay && ! $ingredient->is_active) {
            throw ValidationException::withMessages(['ingredient' => 'This ingredient is inactive; reactivate it before receiving stock.']);
        }
        if (! $isReplay && $quantityMilli <= 0) {
            throw ValidationException::withMessages(['quantity_milli' => 'Batch quantity must be positive.']);
        }
        if (! $isReplay && $valuePaisa < 0) {
            throw ValidationException::withMessages(['batch_value_paisa' => 'Batch value cannot be negative.']);
        }
        if (! $isReplay && ! in_array($sourceType, ['manual', 'opening'], true)) {
            throw ValidationException::withMessages(['source_type' => 'Only manual or opening batches can be recorded here; purchasing receipts arrive in P3-03.']);
        }
        if (! $isReplay) {
            $this->assertNotExpired($expiryDate, $expiresAt, $tz);
        }

        try {
            return DB::transaction(function () use ($actor, $branch, $ingredient, $quantityMilli, $valuePaisa, $sourceType, $expiryDate, $expiresAt, $receivedAt, $reason, $attrs, $payloadHash, $tz) {
                $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'receipt', $payloadHash);
                // Canonical ingredient gate: a receipt and a
                // multi-ingredient serve touching this ingredient
                // serialise, so a serve never decides on a
                // snapshot that half-includes a receipt.
                $this->lockIngredientGates($branch->tenant_id, $branch->id, [$ingredient->id]);

                $winner = $this->batchByIdempotencyKey($branch->tenant_id, $attrs['idempotency_key']);
                if ($winner !== null) {
                    $batch = $this->replayReceipt($winner, $payloadHash);
                    $this->evaluateLowStockAlert($branch, $ingredient->id);

                    return $batch;
                }

                // Re-validate after any gate wait: the ingredient
                // may have been deactivated, or the batch may
                // have expired, while this receipt was queued.
                $freshIngredient = Ingredient::withoutTenantScope()->findOrFail($ingredient->id);
                if (! $freshIngredient->is_active) {
                    throw ValidationException::withMessages(['ingredient' => 'This ingredient is inactive; reactivate it before receiving stock.']);
                }
                $this->assertNotExpired($expiryDate, $expiresAt, $tz);

                // Expiry crosses by the clock alone, with no
                // movement: evaluate the pre-receipt state so a
                // crossing since the last evaluation opens its
                // alert before this receipt can mask it by
                // restoring availability above the point (or
                // exactly onto it). This pre-check alone is not
                // enough — stock can also expire after it, while
                // the batch insert waits (e.g. on an FK key-share
                // against a locked ingredient row) — so the
                // post-receipt evaluations below re-check the
                // excluding-new-batch state at the same instant
                // as the including state.
                $this->evaluateLowStockAlert($branch, $ingredient->id);

                $batch = StockBatch::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'ingredient_id' => $ingredient->id,
                    'received_at' => $receivedAt,
                    'expiry_date' => $expiryDate,
                    'expires_at' => $expiresAt,
                    'quantity_milli' => $quantityMilli,
                    'remaining_milli' => $quantityMilli,
                    'allocated_milli' => 0,
                    'unit_cost_micro' => self::unitCostMicro($quantityMilli, $valuePaisa),
                    'batch_value_paisa' => $valuePaisa,
                    'allocated_value_paisa' => 0,
                    'source_type' => $sourceType,
                    'status' => 'active',
                    'idempotency_key' => $attrs['idempotency_key'],
                    'payload_hash' => $payloadHash,
                ]);

                StockMovement::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'ingredient_id' => $ingredient->id,
                    'batch_id' => $batch->id,
                    'type' => 'receipt',
                    'quantity_milli' => $quantityMilli,
                    'cost_paisa' => $valuePaisa,
                    'reference_type' => 'stock_batch',
                    'reference_id' => $batch->id,
                    'actor_membership_id' => $actor->id,
                    'business_date' => BusinessDate::forBranch($branch),
                    'reason' => $reason,
                    'created_at' => now(),
                ]);
                // Excluding then including the new batch, both
                // at one instant: a crossing that happened after
                // the pre-check (during the insert wait) opens
                // its alert on the excluding evaluation before
                // the including evaluation closes it again — or
                // leaves it open when the receipt lands exactly
                // on the point. Separate instants could straddle
                // the expiry and mask the crossing either way.
                $evaluationInstant = CarbonImmutable::now('UTC');
                $this->evaluateLowStockAlert($branch, $ingredient->id, $batch->id, $evaluationInstant);
                $this->evaluateLowStockAlert($branch, $ingredient->id, null, $evaluationInstant);

                return $batch;
            });
        } catch (QueryException $e) {
            $this->assertIdempotencyKeyMatches($branch->tenant_id, $attrs['idempotency_key'], 'receipt', $payloadHash);
            // Concurrent same-key receipt won the unique index.
            $winner = $this->batchByIdempotencyKey($branch->tenant_id, $attrs['idempotency_key']);
            if ($winner !== null) {
                return $this->replayReceipt($winner, $payloadHash);
            }
            throw $e;
        }
    }

    /** Default operational waste threshold (plan 11.2): BDT 500 in paisa; tenant-configurable. */
    public const WASTE_THRESHOLD_PAISA = 50_000;

    /** Default manager write-off ceiling (plan 11.2): BDT 5,000 in paisa; tenant-configurable. */
    public const MANAGER_WRITEOFF_CEILING_PAISA = 500_000;

    /**
     * Record waste/spoilage of unserved stock (plan 4.3): FEFO
     * allocation at recording time so the cost is real, one
     * movement per batch, never a shortage record — insufficient
     * stock rejects the whole recording unchanged. Value decides
     * authority (plan 11.2): up to BDT 500 any
     * inventory.movements.record role (cashier/kitchen included),
     * above that inventory.writeoff with a BDT 5,000 manager
     * ceiling and owner above it.
     *
     * Waste against an already-served order item never deducts
     * again (plan 4.3): with order_item_id set and a deduction
     * present, this writes one informational zero-quantity
     * movement linked to that deduction and touches no batch.
     *
     * Idempotent per tenant key (plan 10.5): the key sits on the
     * first movement, every movement carries the group id, and
     * an exact retry returns the original group.
     *
     * @param  array{type?: string, quantity_milli?: int, reason?: string, idempotency_key: string, order_item_id?: int|null}  $attrs
     * @return Collection<int, StockMovement>
     */
    public function recordMovement(TenantMembership $actor, Branch $branch, Ingredient $ingredient, array $attrs): Collection
    {
        $this->assertBranchActor($actor, $branch, 'inventory.movements.record');
        if ($ingredient->tenant_id !== $branch->tenant_id) {
            throw ValidationException::withMessages(['ingredient' => 'Ingredient belongs to another restaurant.']);
        }
        $type = $attrs['type'] ?? '';
        $quantityMilli = (int) ($attrs['quantity_milli'] ?? 0);
        $reason = trim((string) ($attrs['reason'] ?? ''));
        $orderItemId = isset($attrs['order_item_id']) ? (int) $attrs['order_item_id'] : null;
        if (! in_array($type, ['waste', 'spoilage'], true)) {
            throw ValidationException::withMessages(['type' => 'Only waste or spoilage can be recorded here.']);
        }
        if ($quantityMilli <= 0) {
            throw ValidationException::withMessages(['quantity_milli' => 'Quantity must be positive.']);
        }
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reason code is required.']);
        }
        if (in_array(strtolower($reason), ['expiry', 'expired'], true)) {
            // Expiry spoilage targets the actual expired batch
            // only (plan 4.2); FEFO here would consume unexpired
            // stock and mislabel it as expiry.
            throw ValidationException::withMessages([
                'reason' => 'Expiry spoilage must write off the expired batch itself, not FEFO stock.',
            ]);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([
            $branch->id, $ingredient->id, $type, $quantityMilli, $reason, $orderItemId,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($actor, $branch, $ingredient, $type, $quantityMilli, $reason, $orderItemId, $attrs, $payloadHash) {
                $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'movement', $payloadHash);
                $this->lockIngredientGates($branch->tenant_id, $branch->id, [$ingredient->id]);

                $replay = $this->movementGroupByKey($branch->tenant_id, $attrs['idempotency_key'], $payloadHash);
                if ($replay !== null) {
                    return $replay;
                }

                $groupId = (string) Str::uuid();
                $base = [
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'ingredient_id' => $ingredient->id,
                    'type' => $type,
                    'reference_type' => $orderItemId !== null ? 'order_item' : 'stock_movement',
                    'reference_id' => $orderItemId,
                    'actor_membership_id' => $actor->id,
                    'business_date' => BusinessDate::forBranch($branch),
                    'reason' => $reason,
                    'movement_group_id' => $groupId,
                    'created_at' => now(),
                ];

                if ($orderItemId !== null) {
                    // Served-item waste is informational (plan 4.3).
                    $item = OrderItem::withoutTenantScope()
                        ->where('tenant_id', $branch->tenant_id)
                        ->whereHas('order', fn ($q) => $q->where('branch_id', $branch->id))
                        ->find($orderItemId);
                    $deduction = $item === null ? null : StockDeduction::withoutTenantScope()
                        ->where('order_item_id', $item->id)->first();
                    if ($item === null || $item->fulfilment_status !== 'served' || $deduction === null) {
                        throw ValidationException::withMessages([
                            'order_item_id' => 'Informational waste needs a served item with a posted deduction.',
                        ]);
                    }

                    return collect([StockMovement::create(array_merge($base, [
                        'batch_id' => null,
                        'deduction_id' => $deduction->id,
                        'quantity_milli' => 0,
                        'cost_paisa' => 0,
                        'idempotency_key' => $attrs['idempotency_key'],
                        'payload_hash' => $payloadHash,
                    ]))]);
                }

                $candidates = $this->lockedCandidates($branch, $ingredient->id);
                $plan = $this->planConsumption($candidates, $quantityMilli);
                if ($plan === null) {
                    throw ValidationException::withMessages([
                        'quantity_milli' => 'Not enough available stock to record this '.$type.'.',
                    ]);
                }
                $this->assertWriteoffAuthority($actor, $branch, $plan['total_cost_paisa']);

                $movements = $this->postConsumption($base, $plan, $attrs['idempotency_key'], $payloadHash);
                $this->evaluateLowStockAlert($branch, $ingredient->id);

                return $movements;
            });
        } catch (QueryException $e) {
            $this->assertIdempotencyKeyMatches($branch->tenant_id, $attrs['idempotency_key'], 'movement', $payloadHash);
            $replay = $this->movementGroupByKey($branch->tenant_id, $attrs['idempotency_key'], $payloadHash);
            if ($replay !== null) {
                return $replay;
            }
            throw $e;
        }
    }

    /**
     * Expiry write-off (plan 4.2): a spoilage movement targeting
     * the actual expired batch, consuming its whole remaining
     * quantity at its preserved remaining value — never a FEFO
     * allocation across other batches. Same value thresholds as
     * waste. Idempotent per tenant key.
     *
     * @param  array{idempotency_key: string, reason?: string}  $attrs
     */
    public function writeOffExpiredBatch(TenantMembership $actor, StockBatch $batch, array $attrs): StockMovement
    {
        $branch = Branch::withoutTenantScope()->findOrFail($batch->branch_id);
        $this->assertBranchActor($actor, $branch, 'inventory.movements.record');
        $reason = strtolower(trim((string) ($attrs['reason'] ?? 'expiry'))) ?: 'expiry';
        if ($reason !== 'expiry') {
            throw ValidationException::withMessages(['reason' => 'Expiry write-off reason must be expiry.']);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode(['expiry_writeoff', $batch->id, $reason], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($actor, $branch, $batch, $reason, $attrs, $payloadHash) {
                $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'expiry_writeoff', $payloadHash);
                $this->lockIngredientGates($branch->tenant_id, $branch->id, [$batch->ingredient_id]);

                $replay = $this->movementGroupByKey($branch->tenant_id, $attrs['idempotency_key'], $payloadHash);
                if ($replay !== null) {
                    return $replay->firstOrFail();
                }

                $locked = StockBatch::withoutTenantScope()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
                if ($locked->remaining_milli <= 0 || $locked->status === 'written_off') {
                    throw ValidationException::withMessages(['batch' => 'This batch has nothing left to write off.']);
                }
                if (! $this->isExpired($locked, $this->branchTimezone($branch))) {
                    throw ValidationException::withMessages(['batch' => 'This batch has not expired yet.']);
                }
                $cost = self::isUnknownCost($locked)
                    ? null
                    : self::cumulativeAllocationCost($locked, $locked->remaining_milli);
                $this->assertWriteoffAuthority($actor, $branch, $cost);

                $movement = StockMovement::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'ingredient_id' => $locked->ingredient_id,
                    'batch_id' => $locked->id,
                    'type' => 'spoilage',
                    'quantity_milli' => -$locked->remaining_milli,
                    'cost_paisa' => $cost === null ? null : -$cost,
                    'reference_type' => 'stock_batch',
                    'reference_id' => $locked->id,
                    'actor_membership_id' => $actor->id,
                    'business_date' => BusinessDate::forBranch($branch),
                    'reason' => $reason,
                    'movement_group_id' => (string) Str::uuid(),
                    'idempotency_key' => $attrs['idempotency_key'],
                    'payload_hash' => $payloadHash,
                    'created_at' => now(),
                ]);
                $locked->forceFill([
                    'allocated_milli' => self::toInt(bcadd((string) $locked->allocated_milli, (string) $locked->remaining_milli)),
                    'allocated_value_paisa' => self::toInt(bcadd((string) $locked->allocated_value_paisa, (string) ($cost ?? 0))),
                    'remaining_milli' => 0,
                    'status' => 'written_off',
                    'version' => $locked->version + 1,
                ])->save();
                $this->evaluateLowStockAlert($branch, $locked->ingredient_id);

                return $movement;
            });
        } catch (QueryException $e) {
            $this->assertIdempotencyKeyMatches($branch->tenant_id, $attrs['idempotency_key'], 'expiry_writeoff', $payloadHash);
            $replay = $this->movementGroupByKey($branch->tenant_id, $attrs['idempotency_key'], $payloadHash);
            if ($replay !== null) {
                return $replay->firstOrFail();
            }
            throw $e;
        }
    }

    /**
     * Daily expiry sweep (plan 4.2): mark active batches whose
     * branch-local expiry has passed as expired. No movement —
     * the quantity stays on the batch until an explicit expiry
     * write-off consumes it. Allocation independently re-checks
     * expiry, so a missed sweep can never allocate expired stock.
     * Idempotent catch-up scan; returns batches marked.
     *
     * Caveat: branches are swept sequentially and passes are
     * bounded per branch (MAX_EXPIRY_SWEEP_PASSES_PER_BRANCH),
     * so one branch cannot starve the rest, but a very large
     * branch count can still make the hourly run exceed an hour
     * (the schedule is withoutOverlapping, so the next run is
     * skipped, not queued). Marking and sweep-opened alerts are
     * then delayed; allocation/availability stay correct
     * because they re-check expiry themselves, and receipt /
     * serve / waste evaluations record crossings meanwhile.
     */
    public function markExpiredBatches(?Branch $branch = null): int
    {
        $branches = $branch !== null
            ? collect([$branch])
            : Branch::withoutTenantScope()->get();
        $marked = 0;
        foreach ($branches as $candidate) {
            $tz = $this->branchTimezone($candidate);
            // Repeat passes until a snapshot finds nothing due,
            // bounded per branch: a batch can cross expiry after
            // the snapshot (while this sweep waits on gates/batch
            // locks) for an ingredient the snapshot never gated,
            // and that crossing belongs to this sweep call, not
            // the next hourly run — but an unbounded loop would
            // let a continuous stream of expiries in this branch
            // starve every later branch. Past the bound the
            // remainder waits for the next sweep (see caveat in
            // the docblock).
            for ($pass = 0; $pass < self::MAX_EXPIRY_SWEEP_PASSES_PER_BRANCH; $pass++) {
                // Due-only, evaluated fresh on each call: expiry_date
                // before the branch-local today, or expires_at at or
                // before now (UTC) — the same rule isExpired applies.
                $passNow = CarbonImmutable::now('UTC');
                $due = function ($query) use ($tz, $passNow) {
                    $branchToday = $passNow->setTimezone($tz)->toDateString();
                    $now = $passNow;
                    $query->where(fn ($q) => $q->whereNotNull('expiry_date')->where('expiry_date', '<', $branchToday))
                        ->orWhere(fn ($q) => $q->whereNotNull('expires_at')->where('expires_at', '<=', $now));
                };
                // Canonical lock order, same as every other stock
                // writer: ingredient gates (id order) before batch
                // row locks. Locking batches first inverted against
                // serves/resolutions holding a gate and waiting on
                // a batch (deadlock). The snapshot is due-only, and
                // the locked query below is restricted to exactly
                // those gated ingredients: a due batch for an
                // ingredient that appears after the snapshot was
                // never gated, so locking it would break the order
                // (concurrent sweeps with disjoint stale snapshots
                // deadlock on each other's ungated batches). It
                // waits for the next pass of this sweep, which
                // snapshots and gates it properly.
                $ingredientIds = StockBatch::withoutTenantScope()
                    ->where('tenant_id', $candidate->tenant_id)
                    ->where('branch_id', $candidate->id)
                    ->where('status', 'active')
                    ->where('remaining_milli', '>', 0)
                    ->where($due)
                    ->distinct()
                    ->pluck('ingredient_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                if ($ingredientIds === []) {
                    break;
                }
                $marked += DB::transaction(function () use ($candidate, $tz, $ingredientIds, $due, $passNow) {
                    $this->lockIngredientGates($candidate->tenant_id, $candidate->id, $ingredientIds);
                    $batches = StockBatch::withoutTenantScope()
                        ->where('tenant_id', $candidate->tenant_id)
                        ->where('branch_id', $candidate->id)
                        ->whereIn('ingredient_id', $ingredientIds)
                        ->where('status', 'active')
                        ->where('remaining_milli', '>', 0)
                        ->where($due)
                        ->orderBy('ingredient_id')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->filter(fn (StockBatch $batch) => $this->isExpired($batch, $tz, $passNow));
                    foreach ($batches as $batch) {
                        $batch->forceFill(['status' => 'expired', 'version' => $batch->version + 1])->save();
                    }
                    // Expiry drops availability without a movement;
                    // the sweep is where that crossing is evaluated.
                    foreach ($batches->pluck('ingredient_id')->unique() as $ingredientId) {
                        $this->evaluateLowStockAlert($candidate, (int) $ingredientId);
                    }

                    return $batches->count();
                });
            }
        }

        return $marked;
    }

    /**
     * Resolve an unresolved shortage explicitly (plan 4.1) —
     * a later receipt never auto-resolves it. Modes:
     *  - accept: variance accepted; one zero-quantity correcting
     *    movement, no stock touched;
     *  - allocate: correcting shortage_resolution movements
     *    consume current FEFO stock and complete the deduction's
     *    actual cost; insufficient stock fails unchanged.
     * Manager/owner only (inventory.writeoff). Idempotent per
     * key; a resolved shortage rejects any different resolution.
     *
     * @param  array{mode?: string, reason?: string, idempotency_key: string}  $attrs
     */
    public function resolveShortage(TenantMembership $actor, StockShortage $shortage, array $attrs): StockShortage
    {
        $branch = Branch::withoutTenantScope()->findOrFail($shortage->branch_id);
        $this->assertBranchActor($actor, $branch, 'inventory.writeoff');
        $mode = $attrs['mode'] ?? '';
        $reason = trim((string) ($attrs['reason'] ?? ''));
        if (! in_array($mode, ['accept', 'allocate'], true)) {
            throw ValidationException::withMessages(['mode' => 'Resolution mode must be accept or allocate.']);
        }
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A resolution reason is required.']);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$shortage->id, $mode, $reason], JSON_THROW_ON_ERROR));

        try {
            return $this->resolveShortageInTransaction($actor, $branch, $shortage, $mode, $reason, $attrs, $payloadHash);
        } catch (QueryException $e) {
            $this->assertIdempotencyKeyMatches($branch->tenant_id, $attrs['idempotency_key'], 'shortage_resolution', $payloadHash);
            $resolved = StockShortage::withoutTenantScope()->whereKey($shortage->id)->first();
            if ($resolved !== null && $resolved->status === 'resolved'
                && $resolved->resolution_idempotency_key === $attrs['idempotency_key']
                && hash_equals((string) $resolved->resolution_payload_hash, $payloadHash)) {
                return $resolved;
            }
            throw $e;
        }
    }

    /** @param array{mode?: string, reason?: string, idempotency_key: string} $attrs */
    private function resolveShortageInTransaction(TenantMembership $actor, Branch $branch, StockShortage $shortage, string $mode, string $reason, array $attrs, string $payloadHash): StockShortage
    {
        return DB::transaction(function () use ($actor, $branch, $shortage, $mode, $reason, $attrs, $payloadHash) {
            // Canonical order: registry claim -> ingredient gate
            // -> shortage -> deduction -> batches -> movements.
            // Concurrent resolutions (same shortage, or two
            // shortages of one deduction) serialise on the gate
            // or the deduction lock, never deadlock.
            $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'shortage_resolution', $payloadHash);
            $this->lockIngredientGates($branch->tenant_id, $branch->id, [$shortage->ingredient_id]);

            $locked = StockShortage::withoutTenantScope()->whereKey($shortage->id)->lockForUpdate()->firstOrFail();
            $deduction = StockDeduction::withoutTenantScope()
                ->whereKey($locked->deduction_id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'resolved') {
                if ($locked->resolution_idempotency_key === $attrs['idempotency_key']
                    && hash_equals((string) $locked->resolution_payload_hash, $payloadHash)) {
                    return $locked;
                }
                throw ValidationException::withMessages(['shortage' => 'This shortage is already resolved.']);
            }

            $base = [
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->id,
                'ingredient_id' => $locked->ingredient_id,
                'deduction_id' => $locked->deduction_id,
                'type' => 'shortage_resolution',
                'reference_type' => 'stock_shortage',
                'reference_id' => $locked->id,
                'actor_membership_id' => $actor->id,
                'business_date' => BusinessDate::forBranch($branch),
                'reason' => $reason,
                'movement_group_id' => (string) Str::uuid(),
                'created_at' => now(),
            ];

            if ($mode === 'accept') {
                $movements = collect([StockMovement::create(array_merge($base, [
                    'batch_id' => null,
                    'quantity_milli' => 0,
                    'cost_paisa' => 0,
                    'idempotency_key' => $attrs['idempotency_key'],
                    'payload_hash' => $payloadHash,
                ]))]);
                $addedCost = 0;
            } else {
                $candidates = $this->lockedCandidates($branch, $locked->ingredient_id);
                $plan = $this->planConsumption($candidates, $locked->quantity_milli);
                if ($plan === null) {
                    throw ValidationException::withMessages([
                        'quantity_milli' => 'Not enough available stock to allocate against this shortage.',
                    ]);
                }
                $movements = $this->postConsumption($base, $plan, $attrs['idempotency_key'], $payloadHash, $deduction->id);
                $addedCost = $plan['total_cost_paisa'];
            }

            $locked->forceFill([
                'status' => 'resolved',
                'resolved_by_movement_id' => $movements->first()->id,
                'resolved_by_membership_id' => $actor->id,
                'resolved_at' => now(),
                'resolution_mode' => $mode,
                'resolution_reason' => $reason,
                'resolution_idempotency_key' => $attrs['idempotency_key'],
                'resolution_payload_hash' => $payloadHash,
            ])->save();

            $stillOpen = StockShortage::withoutTenantScope()
                ->where('deduction_id', $deduction->id)
                ->where('status', 'unresolved')
                ->exists();
            $deduction->forceFill([
                'status' => $stillOpen ? 'shortage' : 'posted',
                // Unknown stays unknown: allocating unknown-cost
                // stock (or completing an already unknown total)
                // never becomes a known figure.
                'total_cost_paisa' => $addedCost === null || $deduction->total_cost_paisa === null
                    ? null
                    : self::toInt(bcadd((string) $deduction->total_cost_paisa, (string) $addedCost)),
            ])->save();
            if ($mode === 'allocate') {
                $this->evaluateLowStockAlert($branch, $locked->ingredient_id);
            }

            return $locked;
        });
    }

    /**
     * Set, change or remove (null) the reorder point for one
     * ingredient at one branch (plan 4.3). Owner/manager only
     * (`inventory.alerts.manage`). Evaluates immediately inside
     * the same transaction: setting/raising above current
     * availability opens an alert, lowering below it (or
     * removing the point) closes any open alert.
     */
    public function setReorderPoint(TenantMembership $actor, Branch $branch, Ingredient $ingredient, ?int $reorderPointMilli): ?BranchIngredientReorderPoint
    {
        $this->assertBranchActor($actor, $branch, 'inventory.alerts.manage');
        if ($ingredient->tenant_id !== $branch->tenant_id) {
            throw ValidationException::withMessages(['ingredient' => 'Ingredient belongs to another restaurant.']);
        }
        if ($reorderPointMilli !== null && $reorderPointMilli < 0) {
            throw ValidationException::withMessages(['reorder_point_milli' => 'Reorder point cannot be negative.']);
        }

        return DB::transaction(function () use ($branch, $ingredient, $reorderPointMilli) {
            $this->lockIngredientGates($branch->tenant_id, $branch->id, [$ingredient->id]);
            $config = BranchIngredientReorderPoint::withoutTenantScope()
                ->where('branch_id', $branch->id)
                ->where('ingredient_id', $ingredient->id)
                ->lockForUpdate()
                ->first();

            if ($reorderPointMilli === null) {
                $config?->delete();
                $this->closeOpenLowStockAlert($branch, $ingredient->id, null, $this->availableMilli($branch, $ingredient->id));

                return null;
            }

            if ($config === null) {
                $config = BranchIngredientReorderPoint::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'ingredient_id' => $ingredient->id,
                    'reorder_point_milli' => $reorderPointMilli,
                ]);
            } else {
                $config->forceFill(['reorder_point_milli' => $reorderPointMilli])->save();
            }
            $this->evaluateLowStockAlert($branch, $ingredient->id);

            return $config->fresh();
        });
    }

    /** Review trigger (plan 4.4/11.2): BDT 1,000 in paisa. */
    public const COUNT_REVIEW_THRESHOLD_PAISA = 100_000;

    /**
     * Open a stock count for a branch + ingredient set (plan
     * 4.4). Snapshots physical expected quantities (all batches,
     * expired included — expired stock is still on the shelf
     * until written off) and the movement-ledger watermark,
     * under the canonical ingredient gates, so no writer for
     * these ingredients is mid-flight during the snapshot.
     * Trading is never blocked afterwards: movements posted
     * after the snapshot reconcile at submission/approval.
     * At most one in-flight (open/submitted) count per
     * branch+ingredient, enforced by the lines' active_key
     * unique index. Idempotent per tenant key.
     *
     * @param  array<int, int>  $ingredientIds
     * @param  array{idempotency_key: string}  $attrs
     */
    public function openStockCount(TenantMembership $actor, Branch $branch, array $ingredientIds, array $attrs): StockCount
    {
        $this->assertBranchActor($actor, $branch, 'inventory.counts.record');
        $ids = array_values(array_unique(array_map('intval', $ingredientIds)));
        sort($ids);
        if ($ids === [] || in_array(0, $ids, true)) {
            throw ValidationException::withMessages(['ingredient_ids' => 'Choose at least one ingredient to count.']);
        }
        $ingredients = Ingredient::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->whereIn('id', $ids)
            ->get();
        if ($ingredients->count() !== count($ids)) {
            throw ValidationException::withMessages(['ingredient_ids' => 'An ingredient belongs to another restaurant.']);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$branch->id, $ids], JSON_THROW_ON_ERROR));
        $this->assertIdempotencyKeyMatches($branch->tenant_id, $attrs['idempotency_key'], 'count_open', $payloadHash);

        try {
            return DB::transaction(function () use ($actor, $branch, $ids, $attrs, $payloadHash) {
                $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'count_open', $payloadHash);
                $this->lockIngredientGates($branch->tenant_id, $branch->id, $ids);

                $replay = StockCount::withoutTenantScope()
                    ->where('tenant_id', $branch->tenant_id)
                    ->where('open_idempotency_key', $attrs['idempotency_key'])
                    ->first();
                if ($replay !== null) {
                    if (! hash_equals((string) $replay->open_payload_hash, $payloadHash)) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different count.']);
                    }
                    // A clock-only expiry crossing since the
                    // original open is recorded, not masked.
                    foreach ($ids as $ingredientId) {
                        $this->evaluateLowStockAlert($branch, $ingredientId);
                    }

                    return $replay->load('lines');
                }

                $activeKeys = array_map(fn (int $id) => $branch->id.':'.$id, $ids);
                if (StockCountLine::withoutTenantScope()->whereIn('active_key', $activeKeys)->exists()) {
                    throw ValidationException::withMessages([
                        'ingredient_ids' => 'A count is already in progress for one of these ingredients at this branch.',
                    ]);
                }

                $count = StockCount::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'status' => 'open',
                    'opened_by_membership_id' => $actor->id,
                    'opened_at' => now(),
                    'open_idempotency_key' => $attrs['idempotency_key'],
                    'open_payload_hash' => $payloadHash,
                ]);
                foreach ($ids as $ingredientId) {
                    StockCountLine::create([
                        'tenant_id' => $branch->tenant_id,
                        'stock_count_id' => $count->id,
                        'branch_id' => $branch->id,
                        'ingredient_id' => $ingredientId,
                        'expected_milli' => self::toInt($this->remainingMilli($branch, $ingredientId)),
                        'snapshot_movement_id' => (int) StockMovement::withoutTenantScope()
                            ->where('branch_id', $branch->id)
                            ->where('ingredient_id', $ingredientId)
                            ->max('id'),
                        'active_key' => $branch->id.':'.$ingredientId,
                    ]);
                }

                foreach ($ids as $ingredientId) {
                    $this->evaluateLowStockAlert($branch, $ingredientId);
                }

                return $count->load('lines');
            });
        } catch (QueryException $e) {
            $this->assertIdempotencyKeyMatches($branch->tenant_id, $attrs['idempotency_key'], 'count_open', $payloadHash);
            $replay = StockCount::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('open_idempotency_key', $attrs['idempotency_key'])
                ->first();
            if ($replay !== null && hash_equals((string) $replay->open_payload_hash, $payloadHash)) {
                return $replay->load('lines');
            }
            // The active_key unique index is the backstop when
            // two opens race past the gate check on SQLite.
            if (StockCountLine::withoutTenantScope()
                ->whereIn('active_key', array_map(fn (int $id) => $branch->id.':'.$id, $ids))
                ->exists()) {
                throw ValidationException::withMessages([
                    'ingredient_ids' => 'A count is already in progress for one of these ingredients at this branch.',
                ]);
            }
            throw $e;
        }
    }

    /**
     * Submit counted quantities for every line (plan 4.4).
     * Expected at submission reconciles post-snapshot physical
     * movements: expected_at_submit = snapshot + movements
     * after the watermark (shortage demand is a management
     * estimate, never physical, and is excluded). Variance and
     * its weighted-average value snapshot are stored for the
     * approver. Idempotent per tenant key.
     *
     * @param  array<int, int>  $countedMilliByIngredient
     * @param  array{idempotency_key: string}  $attrs
     */
    public function submitStockCount(TenantMembership $actor, StockCount $count, array $countedMilliByIngredient, array $attrs): StockCount
    {
        $branch = Branch::withoutTenantScope()->findOrFail($count->branch_id);
        $this->assertBranchActor($actor, $branch, 'inventory.counts.record');
        $counted = [];
        foreach ($countedMilliByIngredient as $ingredientId => $milli) {
            $counted[(int) $ingredientId] = (int) $milli;
        }
        ksort($counted);
        if (in_array(true, array_map(fn (int $milli) => $milli < 0, $counted), true)) {
            throw ValidationException::withMessages(['counted_milli' => 'Counted quantity cannot be negative.']);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$count->id, $counted], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $branch, $count, $counted, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'count_submit', $payloadHash);
            $ingredientIds = StockCountLine::withoutTenantScope()
                ->where('stock_count_id', $count->id)
                ->pluck('ingredient_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $this->lockIngredientGates($branch->tenant_id, $branch->id, $ingredientIds);

            $locked = StockCount::withoutTenantScope()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'open') {
                if ($locked->submit_idempotency_key === $attrs['idempotency_key']
                    && hash_equals((string) $locked->submit_payload_hash, $payloadHash)) {
                    foreach ($ingredientIds as $ingredientId) {
                        $this->evaluateLowStockAlert($branch, (int) $ingredientId);
                    }

                    return $locked->load('lines');
                }
                throw ValidationException::withMessages(['count' => 'This count is no longer open for submission.']);
            }

            $lines = StockCountLine::withoutTenantScope()
                ->where('stock_count_id', $locked->id)
                ->orderBy('ingredient_id')
                ->lockForUpdate()
                ->get();
            if (array_keys($counted) !== $lines->pluck('ingredient_id')->map(fn ($id) => (int) $id)->all()) {
                throw ValidationException::withMessages(['counted_milli' => 'Count every ingredient in this count exactly once.']);
            }

            foreach ($lines as $line) {
                $expectedAtSubmit = bcadd(
                    (string) $line->expected_milli,
                    $this->physicalMovementMilli($branch, $line->ingredient_id, $line->snapshot_movement_id),
                );
                $variance = bcsub((string) $counted[$line->ingredient_id], $expectedAtSubmit);
                $line->forceFill([
                    'counted_milli' => $counted[$line->ingredient_id],
                    'submitted_movement_id' => (int) StockMovement::withoutTenantScope()
                        ->where('branch_id', $branch->id)
                        ->where('ingredient_id', $line->ingredient_id)
                        ->max('id'),
                    'expected_at_submit_milli' => self::toInt($expectedAtSubmit),
                    'variance_milli' => self::toInt($variance),
                    'variance_value_paisa' => $this->weightedAverageValuePaisa($branch, $line->ingredient_id, $variance),
                    'counted_value_paisa' => $this->weightedAverageValuePaisa($branch, $line->ingredient_id, (string) $counted[$line->ingredient_id]),
                ])->save();
            }
            $locked->forceFill([
                'status' => 'submitted',
                'submitted_by_membership_id' => $actor->id,
                'submitted_at' => now(),
                'submit_idempotency_key' => $attrs['idempotency_key'],
                'submit_payload_hash' => $payloadHash,
                'rereview_snapshot_hash' => null,
                'returned_for_rereview_at' => null,
                'version' => $locked->version + 1,
            ])->save();
            foreach ($ingredientIds as $ingredientId) {
                $this->evaluateLowStockAlert($branch, (int) $ingredientId);
            }

            return $locked->load('lines');
        });
    }

    /**
     * Approve a submitted count (plan 4.4): recompute expected
     * at approval (snapshot + all physical movements since),
     * carry the counted quantity forward by post-submission
     * movements (physical stock moved since it was counted),
     * and post the difference as count_variance movements —
     * negative FEFO across physical batches (expired first,
     * they are part of physical stock), positive as a new batch
     * at weighted-average cost. The target never goes below
     * zero: stock already consumed after a zero count needs no
     * further adjustment.
     *
     * Separation: the counter cannot approve their own count
     * when the absolute variance value exceeds BDT 1,000 or 2%
     * of counted value. If the approval-time figures newly
     * cross that trigger (they did not at submission), the
     * count is returned for re-review with the recomputed
     * figures pinned, instead of approving stale numbers.
     * Approval then only proceeds when the caller acknowledges
     * the exact pinned snapshot hash
     * (rereview_snapshot_hash): a retry of the returned attempt
     * — same key, or a concurrent approver who never saw the
     * figures — is returned again, never approved. A
     * separation denial likewise persists its outcome on the
     * claim: a same-key retry replays the denial even after
     * later movements drop the trigger (or a fresh attempt has
     * since approved); only a fresh attempt can approve the
     * smaller figures.
     *
     * @param  array{idempotency_key: string, reason?: string, rereview_snapshot_hash?: string}  $attrs
     */
    public function approveStockCount(TenantMembership $actor, StockCount $count, array $attrs): StockCount
    {
        $branch = Branch::withoutTenantScope()->findOrFail($count->branch_id);
        $this->assertBranchActor($actor, $branch, 'inventory.counts.approve');
        $reason = trim((string) ($attrs['reason'] ?? '')) ?: 'count_variance';
        $rereviewAck = isset($attrs['rereview_snapshot_hash']) ? (string) $attrs['rereview_snapshot_hash'] : null;
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$count->id, $reason, $rereviewAck], JSON_THROW_ON_ERROR));

        $result = DB::transaction(function () use ($actor, $branch, $count, $reason, $rereviewAck, $attrs, $payloadHash) {
            $priorOutcome = $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'count_approve', $payloadHash);
            $ingredientIds = StockCountLine::withoutTenantScope()
                ->where('stock_count_id', $count->id)
                ->pluck('ingredient_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $this->lockIngredientGates($branch->tenant_id, $branch->id, $ingredientIds);

            $locked = StockCount::withoutTenantScope()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if ($priorOutcome === 'rereview' || $priorOutcome === 'denied') {
                // Persisted outcome of this exact attempt: replay
                // it even if later movements dropped the trigger
                // (or a fresh attempt has since approved). The
                // retry must not become an approval the approver
                // never re-made on the pinned figures — nor, for
                // a separation denial, one the counter was barred
                // from making when they attempted it.
                foreach ($ingredientIds as $ingredientId) {
                    $this->evaluateLowStockAlert($branch, (int) $ingredientId);
                }

                return $priorOutcome;
            }
            if ($locked->status === 'approved') {
                if ($locked->approve_idempotency_key === $attrs['idempotency_key']
                    && hash_equals((string) $locked->approve_payload_hash, $payloadHash)) {
                    return $locked->load('lines');
                }
                throw ValidationException::withMessages(['count' => 'This count is already approved.']);
            }
            if ($locked->status !== 'submitted') {
                throw ValidationException::withMessages(['count' => 'Only a submitted count can be approved.']);
            }

            $lines = StockCountLine::withoutTenantScope()
                ->where('stock_count_id', $locked->id)
                ->orderBy('ingredient_id')
                ->lockForUpdate()
                ->get();

            // Record any clock-only expiry crossing that
            // happened while the count was in flight before a
            // positive variance can mask it (paired excl/incl
            // evaluation at posting covers expiry during the
            // approval itself).
            foreach ($lines as $line) {
                $this->evaluateLowStockAlert($branch, $line->ingredient_id);
            }

            // Plan every line before posting anything.
            $plans = [];
            $totalAbsValue = '0';
            $totalCountedValue = '0';
            $unknownValue = false;
            foreach ($lines as $line) {
                $expectedAtApproval = bcadd(
                    (string) $line->expected_milli,
                    $this->physicalMovementMilli($branch, $line->ingredient_id, $line->snapshot_movement_id),
                );
                $postSubmit = $this->physicalMovementMilli(
                    $branch,
                    $line->ingredient_id,
                    (int) $line->submitted_movement_id,
                );
                $effectiveCounted = bcadd((string) $line->counted_milli, $postSubmit);
                $target = bccomp($effectiveCounted, '0') < 0 ? '0' : $effectiveCounted;
                $adjustment = bcsub($target, $expectedAtApproval);

                $consumption = null;
                if (bccomp($adjustment, '0') < 0) {
                    $candidates = $this->lockedPhysicalCandidates($branch, $line->ingredient_id);
                    $consumption = $this->planConsumption($candidates, self::toInt(bcsub('0', $adjustment)));
                    if ($consumption === null) {
                        throw ValidationException::withMessages([
                            'count' => 'Physical batches cannot cover the negative variance; the ledger and batches disagree.',
                        ]);
                    }
                    // Consuming unknown-cost stock: the
                    // adjustment value is unknown, not the zero
                    // the batch carries.
                    $adjustmentValue = $consumption['total_cost_paisa'] === null
                        ? null
                        : -$consumption['total_cost_paisa'];
                    if ($adjustmentValue === null) {
                        $unknownValue = true;
                    }
                } elseif (bccomp($adjustment, '0') > 0) {
                    $adjustmentValue = $this->weightedAverageValuePaisa($branch, $line->ingredient_id, $adjustment);
                    if ($adjustmentValue === null) {
                        // No cost basis anywhere: the batch is
                        // created with unknown-cost provenance
                        // (source_type + null movement/line
                        // values), and the unknown value forces
                        // the review trigger below instead of
                        // silently valuing it at zero — and it
                        // never becomes a zero cost basis for
                        // later counts.
                        $unknownValue = true;
                    }
                } else {
                    $adjustmentValue = 0;
                }
                $countedValue = $this->weightedAverageValuePaisa($branch, $line->ingredient_id, (string) $line->counted_milli);
                if ($countedValue === null && bccomp($adjustment, '0') !== 0) {
                    $unknownValue = true;
                    $countedValue = 0;
                }
                $totalAbsValue = bcadd($totalAbsValue, (string) abs((int) $adjustmentValue));
                $totalCountedValue = bcadd($totalCountedValue, (string) ($countedValue ?? 0));
                $plans[] = [
                    'line' => $line,
                    'expected_at_approval' => self::toInt($expectedAtApproval),
                    'adjustment' => self::toInt($adjustment),
                    'adjustment_value' => $adjustmentValue,
                    'unknown_cost' => $adjustmentValue === null,
                    'consumption' => $consumption,
                ];
            }

            $trigger = $unknownValue
                || bccomp($totalAbsValue, (string) self::COUNT_REVIEW_THRESHOLD_PAISA) > 0
                || bccomp(bcmul($totalAbsValue, '50'), $totalCountedValue) > 0;
            if ($trigger && $locked->submitted_by_membership_id === $actor->id) {
                // Persist the denied outcome on the claim, then
                // return (committing the expiry-crossing
                // evaluation above) and throw outside, so a
                // denied approval does not roll the alert back.
                // A same-key retry replays this denial even if
                // the trigger later drops; only a fresh attempt
                // can approve the smaller figures.
                $this->persistIdempotencyOutcome($branch->tenant_id, $attrs['idempotency_key'], 'denied');

                return 'denied';
            }

            $submitAbsValue = '0';
            $submitCountedValue = '0';
            $submitUnknown = false;
            foreach ($lines as $line) {
                if ($line->variance_value_paisa === null && $line->variance_milli !== 0) {
                    $submitUnknown = true;
                }
                $submitAbsValue = bcadd($submitAbsValue, (string) abs((int) $line->variance_value_paisa));
                $submitCountedValue = bcadd($submitCountedValue, (string) (int) $line->counted_value_paisa);
            }
            $submitTrigger = $submitUnknown
                || bccomp($submitAbsValue, (string) self::COUNT_REVIEW_THRESHOLD_PAISA) > 0
                || bccomp(bcmul($submitAbsValue, '50'), $submitCountedValue) > 0;

            if ($trigger && ! $submitTrigger) {
                $snapshotHash = hash('sha256', json_encode(array_map(
                    fn (array $plan) => [$plan['line']->ingredient_id, $plan['expected_at_approval'], $plan['adjustment'], $plan['adjustment_value']],
                    $plans,
                ), JSON_THROW_ON_ERROR));
                $acknowledged = $rereviewAck !== null && hash_equals($snapshotHash, $rereviewAck);
                if (! $acknowledged) {
                    // Return for re-review: pin the recomputed
                    // figures and commit that return, posting
                    // no adjustment. The approve claim is kept:
                    // retrying this attempt (same key) repeats
                    // the re-review outcome, and adding an
                    // acknowledgement under the same key is a
                    // payload conflict. Only a fresh attempt
                    // acknowledging the exact pinned hash — the
                    // approver has seen these figures — proceeds.
                    // A concurrent approver who never saw them
                    // cannot acknowledge and is returned too.
                    if ($locked->rereview_snapshot_hash !== $snapshotHash) {
                        foreach ($plans as $plan) {
                            $plan['line']->forceFill([
                                'expected_at_approval_milli' => $plan['expected_at_approval'],
                                'adjustment_milli' => $plan['adjustment'],
                                'adjustment_value_paisa' => $plan['adjustment_value'],
                            ])->save();
                        }
                        $locked->forceFill([
                            'rereview_snapshot_hash' => $snapshotHash,
                            'returned_for_rereview_at' => now(),
                            'version' => $locked->version + 1,
                        ])->save();
                    }

                    $this->persistIdempotencyOutcome($branch->tenant_id, $attrs['idempotency_key'], 'rereview');

                    return 'rereview';
                }
            }

            foreach ($plans as $plan) {
                $line = $plan['line'];
                $base = [
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'ingredient_id' => $line->ingredient_id,
                    'type' => 'count_variance',
                    'reference_type' => 'stock_count',
                    'reference_id' => $locked->id,
                    'actor_membership_id' => $actor->id,
                    'business_date' => BusinessDate::forBranch($branch),
                    'reason' => $reason,
                    'movement_group_id' => (string) Str::uuid(),
                    'created_at' => now(),
                ];
                $movementKey = $attrs['idempotency_key'].':'.$line->ingredient_id;
                $createdBatchId = null;
                if ($plan['adjustment'] < 0) {
                    foreach ($plan['consumption']['takes'] as $index => $take) {
                        $batch = $take['batch'];
                        StockMovement::create(array_merge($base, [
                            'batch_id' => $batch->id,
                            'quantity_milli' => -$take['quantity_milli'],
                            'cost_paisa' => $take['cost_paisa'] === null ? null : -$take['cost_paisa'],
                            'idempotency_key' => $index === 0 ? $movementKey : null,
                            'payload_hash' => $index === 0 ? $payloadHash : null,
                        ]));
                        $remaining = self::toInt(bcsub((string) $batch->remaining_milli, (string) $take['quantity_milli']));
                        $batch->forceFill([
                            'remaining_milli' => $remaining,
                            'allocated_milli' => self::toInt(bcadd((string) $batch->allocated_milli, (string) $take['quantity_milli'])),
                            'allocated_value_paisa' => self::toInt(bcadd((string) $batch->allocated_value_paisa, (string) ($take['cost_paisa'] ?? 0))),
                            // A partly consumed expired batch
                            // stays expired, never revives.
                            'status' => $remaining === 0 ? 'depleted' : $batch->status,
                            'version' => $batch->version + 1,
                        ])->save();
                    }
                } elseif ($plan['adjustment'] > 0) {
                    $batch = StockBatch::create([
                        'tenant_id' => $branch->tenant_id,
                        'branch_id' => $branch->id,
                        'ingredient_id' => $line->ingredient_id,
                        'received_at' => CarbonImmutable::now('UTC'),
                        'expiry_date' => null,
                        'expires_at' => null,
                        'quantity_milli' => $plan['adjustment'],
                        'remaining_milli' => $plan['adjustment'],
                        'allocated_milli' => 0,
                        'unit_cost_micro' => self::unitCostMicro($plan['adjustment'], (int) $plan['adjustment_value']),
                        'batch_value_paisa' => (int) $plan['adjustment_value'],
                        'allocated_value_paisa' => 0,
                        'source_type' => $plan['unknown_cost'] ? 'count_variance_unknown_cost' : 'count_variance',
                        'source_id' => $locked->id,
                        'status' => 'active',
                        'idempotency_key' => $movementKey,
                        'payload_hash' => $payloadHash,
                    ]);
                    $createdBatchId = $batch->id;
                    StockMovement::create(array_merge($base, [
                        'batch_id' => $batch->id,
                        'quantity_milli' => $plan['adjustment'],
                        'cost_paisa' => $plan['unknown_cost'] ? null : $plan['adjustment_value'],
                        'idempotency_key' => $movementKey,
                        'payload_hash' => $payloadHash,
                    ]));
                }
                $line->forceFill([
                    'expected_at_approval_milli' => $plan['expected_at_approval'],
                    'adjustment_milli' => $plan['adjustment'],
                    'adjustment_value_paisa' => $plan['adjustment_value'],
                    'active_key' => null,
                ])->save();
                if ($plan['adjustment'] > 0) {
                    // Expiry during the approval itself: paired
                    // excluding/including evaluation at one
                    // instant, like a receipt, so the created
                    // batch cannot mask the crossing.
                    $instant = CarbonImmutable::now('UTC');
                    $this->evaluateLowStockAlert($branch, $line->ingredient_id, $createdBatchId, $instant);
                    $this->evaluateLowStockAlert($branch, $line->ingredient_id, null, $instant);
                } else {
                    $this->evaluateLowStockAlert($branch, $line->ingredient_id);
                }
            }

            $locked->forceFill([
                'status' => 'approved',
                'approved_by_membership_id' => $actor->id,
                'approved_at' => now(),
                'approve_idempotency_key' => $attrs['idempotency_key'],
                'approve_payload_hash' => $payloadHash,
                'version' => $locked->version + 1,
            ])->save();

            return $locked->load('lines');
        });

        if ($result === 'denied') {
            throw new AuthorizationException(
                'The counter cannot approve their own count when the variance exceeds BDT 1,000 or 2% of counted value.',
            );
        }
        if ($result === 'rereview') {
            throw ValidationException::withMessages([
                'count' => 'The recomputed variance now crosses the review trigger; the count is returned for re-review with the updated figures.',
            ]);
        }

        return $result;
    }

    /**
     * Reject an open/submitted count (plan 4.4): no adjustment
     * posts and the in-flight guard frees. Approvers may reject
     * any count; the opener/counter may abandon their own.
     * Idempotent per tenant key.
     *
     * @param  array{idempotency_key: string, reason?: string}  $attrs
     */
    public function rejectStockCount(TenantMembership $actor, StockCount $count, array $attrs): StockCount
    {
        $branch = Branch::withoutTenantScope()->findOrFail($count->branch_id);
        $isApprover = $actor->tenant_id === $branch->tenant_id
            && ($actor->branch_id === null || (int) $actor->branch_id === (int) $branch->id)
            && RolePermissions::allows($actor, 'inventory.counts.approve');
        $isCounter = $actor->tenant_id === $branch->tenant_id
            && ($actor->branch_id === null || (int) $actor->branch_id === (int) $branch->id)
            && RolePermissions::allows($actor, 'inventory.counts.record')
            && in_array($actor->id, [$count->opened_by_membership_id, $count->submitted_by_membership_id], true);
        if (! $isApprover && ! $isCounter) {
            throw new AuthorizationException('You cannot reject this count.');
        }
        $reason = trim((string) ($attrs['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$count->id, $reason], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $branch, $count, $reason, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'count_reject', $payloadHash);
            $ingredientIds = StockCountLine::withoutTenantScope()
                ->where('stock_count_id', $count->id)
                ->pluck('ingredient_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $this->lockIngredientGates($branch->tenant_id, $branch->id, $ingredientIds);

            $locked = StockCount::withoutTenantScope()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'rejected') {
                if ($locked->reject_idempotency_key === $attrs['idempotency_key']
                    && hash_equals((string) $locked->reject_payload_hash, $payloadHash)) {
                    foreach ($ingredientIds as $ingredientId) {
                        $this->evaluateLowStockAlert($branch, (int) $ingredientId);
                    }

                    return $locked->load('lines');
                }
                throw ValidationException::withMessages(['count' => 'This count is already rejected.']);
            }
            if ($locked->status === 'approved') {
                throw ValidationException::withMessages(['count' => 'An approved count cannot be rejected.']);
            }

            foreach ($ingredientIds as $ingredientId) {
                $this->evaluateLowStockAlert($branch, (int) $ingredientId);
            }
            StockCountLine::withoutTenantScope()
                ->where('stock_count_id', $locked->id)
                ->update(['active_key' => null]);
            $locked->forceFill([
                'status' => 'rejected',
                'rejected_by_membership_id' => $actor->id,
                'rejected_at' => now(),
                'reject_reason' => $reason,
                'reject_idempotency_key' => $attrs['idempotency_key'],
                'reject_payload_hash' => $payloadHash,
                'version' => $locked->version + 1,
            ])->save();

            return $locked->load('lines');
        });
    }

    /**
     * Request a branch transfer (plan 4.5). No stock moves yet:
     * approval allocates FEFO and posts transfer_out. Lines are
     * ingredient_id => quantity_milli, each positive.
     * Idempotent per tenant key.
     *
     * @param  array<int, int>  $linesMilliByIngredient
     * @param  array{idempotency_key: string}  $attrs
     */
    public function requestStockTransfer(TenantMembership $actor, Branch $from, Branch $to, array $linesMilliByIngredient, array $attrs): StockTransfer
    {
        $this->assertTransferActor($actor, $from);
        if ($to->tenant_id !== $from->tenant_id) {
            throw ValidationException::withMessages(['to_branch' => 'Destination branch belongs to another restaurant.']);
        }
        if ((int) $to->id === (int) $from->id) {
            throw ValidationException::withMessages(['to_branch' => 'Source and destination branches must differ.']);
        }
        $lines = $this->normaliseTransferLines($linesMilliByIngredient);
        $ingredients = Ingredient::withoutTenantScope()
            ->where('tenant_id', $from->tenant_id)
            ->whereIn('id', array_keys($lines))
            ->get();
        if ($ingredients->count() !== count($lines)) {
            throw ValidationException::withMessages(['lines' => 'An ingredient belongs to another restaurant.']);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$from->id, $to->id, $lines], JSON_THROW_ON_ERROR));
        $this->assertIdempotencyKeyMatches($from->tenant_id, $attrs['idempotency_key'], 'transfer_request', $payloadHash);

        try {
            return DB::transaction(function () use ($actor, $from, $to, $lines, $attrs, $payloadHash) {
                $this->claimIdempotencyKey($from->tenant_id, $attrs['idempotency_key'], 'transfer_request', $payloadHash);
                $this->lockTransferGates($from, $to, array_keys($lines));

                $replay = StockTransfer::withoutTenantScope()
                    ->where('tenant_id', $from->tenant_id)
                    ->where('request_idempotency_key', $attrs['idempotency_key'])
                    ->first();
                if ($replay !== null) {
                    if (! hash_equals((string) $replay->request_payload_hash, $payloadHash)) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different transfer.']);
                    }
                    $this->evaluateTransferAlerts($from, $to, array_keys($lines));

                    return $replay->load('lines.allocations');
                }

                $transfer = StockTransfer::create([
                    'tenant_id' => $from->tenant_id,
                    'from_branch_id' => $from->id,
                    'to_branch_id' => $to->id,
                    'status' => 'requested',
                    'requested_by_membership_id' => $actor->id,
                    'requested_at' => now(),
                    'request_idempotency_key' => $attrs['idempotency_key'],
                    'request_payload_hash' => $payloadHash,
                ]);
                foreach ($lines as $ingredientId => $quantityMilli) {
                    StockTransferLine::create([
                        'tenant_id' => $from->tenant_id,
                        'stock_transfer_id' => $transfer->id,
                        'ingredient_id' => $ingredientId,
                        'quantity_milli' => $quantityMilli,
                    ]);
                }
                $this->evaluateTransferAlerts($from, $to, array_keys($lines));

                return $transfer->load('lines.allocations');
            });
        } catch (QueryException $e) {
            $this->assertIdempotencyKeyMatches($from->tenant_id, $attrs['idempotency_key'], 'transfer_request', $payloadHash);
            $replay = StockTransfer::withoutTenantScope()
                ->where('tenant_id', $from->tenant_id)
                ->where('request_idempotency_key', $attrs['idempotency_key'])
                ->first();
            if ($replay !== null && hash_equals((string) $replay->request_payload_hash, $payloadHash)) {
                return $replay->load('lines.allocations');
            }
            throw $e;
        }
    }

    /**
     * Approve a requested transfer (plan 4.5): lock source
     * batches FEFO per line, write one allocation per source
     * batch preserving its individual cost/expiry/allocated
     * paisa value, and post transfer_out movements. From here
     * the stock is available at neither branch and valued in
     * transit at source costs until received (or cancelled,
     * which reverses exactly). Insufficient unexpired source
     * stock on any line rejects the whole approval unchanged.
     * Idempotent per tenant key.
     *
     * @param  array{idempotency_key: string, reason?: string}  $attrs
     */
    public function approveStockTransfer(TenantMembership $actor, StockTransfer $transfer, array $attrs): StockTransfer
    {
        [$from, $to] = $this->transferBranches($transfer);
        $this->assertTransferActor($actor, $from);
        $reason = trim((string) ($attrs['reason'] ?? '')) ?: 'transfer';
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$transfer->id, $reason], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $from, $to, $transfer, $reason, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($from->tenant_id, $attrs['idempotency_key'], 'transfer_approve', $payloadHash);
            $ingredientIds = $this->transferIngredientIds($transfer);
            $this->lockTransferGates($from, $to, $ingredientIds);

            $locked = StockTransfer::withoutTenantScope()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'requested') {
                if ($locked->approve_idempotency_key === $attrs['idempotency_key']
                    && hash_equals((string) $locked->approve_payload_hash, $payloadHash)) {
                    $this->evaluateTransferAlerts($from, $to, $ingredientIds);

                    return $locked->load('lines.allocations');
                }
                throw ValidationException::withMessages(['transfer' => 'This transfer is no longer awaiting approval.']);
            }

            $lines = StockTransferLine::withoutTenantScope()
                ->where('stock_transfer_id', $locked->id)
                ->orderBy('ingredient_id')
                ->lockForUpdate()
                ->get();

            // Plan every line before posting any: approval is
            // all-or-nothing across ingredients.
            $plans = [];
            foreach ($lines as $line) {
                $plan = $this->planConsumption(
                    $this->lockedCandidates($from, $line->ingredient_id),
                    $line->quantity_milli,
                );
                if ($plan === null) {
                    throw ValidationException::withMessages([
                        'quantity_milli' => 'Not enough unexpired stock at the source branch for this transfer.',
                    ]);
                }
                $plans[$line->id] = $plan;
            }

            foreach ($lines as $line) {
                foreach ($plans[$line->id]['takes'] as $take) {
                    $batch = $take['batch'];
                    StockTransferAllocation::create([
                        'tenant_id' => $from->tenant_id,
                        'stock_transfer_line_id' => $line->id,
                        'source_batch_id' => $batch->id,
                        'quantity_milli' => $take['quantity_milli'],
                        'unit_cost_micro' => $take['cost_paisa'] === null ? null : $batch->unit_cost_micro,
                        'allocated_value_paisa' => $take['cost_paisa'],
                        'expiry_date' => $batch->expiry_date?->format('Y-m-d'),
                        'expires_at' => $batch->expires_at,
                    ]);
                    StockMovement::create([
                        'tenant_id' => $from->tenant_id,
                        'branch_id' => $from->id,
                        'ingredient_id' => $line->ingredient_id,
                        'batch_id' => $batch->id,
                        'type' => 'transfer_out',
                        'quantity_milli' => -$take['quantity_milli'],
                        'cost_paisa' => $take['cost_paisa'] === null ? null : -$take['cost_paisa'],
                        'reference_type' => 'stock_transfer',
                        'reference_id' => $locked->id,
                        'actor_membership_id' => $actor->id,
                        'business_date' => BusinessDate::forBranch($from),
                        'reason' => $reason,
                        'created_at' => now(),
                    ]);
                    $batch->forceFill([
                        'remaining_milli' => self::toInt(bcsub((string) $batch->remaining_milli, (string) $take['quantity_milli'])),
                        'allocated_milli' => self::toInt(bcadd((string) $batch->allocated_milli, (string) $take['quantity_milli'])),
                        'allocated_value_paisa' => self::toInt(bcadd((string) $batch->allocated_value_paisa, (string) ($take['cost_paisa'] ?? 0))),
                        'status' => $batch->remaining_milli - $take['quantity_milli'] === 0 ? 'depleted' : 'active',
                        'version' => $batch->version + 1,
                    ])->save();
                }
            }

            $locked->forceFill([
                'status' => 'approved',
                'approved_by_membership_id' => $actor->id,
                'approved_at' => now(),
                'approve_idempotency_key' => $attrs['idempotency_key'],
                'approve_payload_hash' => $payloadHash,
                'version' => $locked->version + 1,
            ])->save();
            $this->evaluateTransferAlerts($from, $to, $ingredientIds);

            return $locked->load('lines.allocations');
        });
    }

    /**
     * Mark an approved transfer dispatched (in transit). No
     * stock effect: it already left the source at approval.
     *
     * @param  array{idempotency_key: string}  $attrs
     */
    public function dispatchStockTransfer(TenantMembership $actor, StockTransfer $transfer, array $attrs): StockTransfer
    {
        [$from, $to] = $this->transferBranches($transfer);
        $this->assertTransferActor($actor, $from);
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$transfer->id], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $from, $to, $transfer, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($from->tenant_id, $attrs['idempotency_key'], 'transfer_dispatch', $payloadHash);
            $ingredientIds = $this->transferIngredientIds($transfer);
            $this->lockTransferGates($from, $to, $ingredientIds);

            $locked = StockTransfer::withoutTenantScope()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'approved') {
                if ($locked->dispatch_idempotency_key === $attrs['idempotency_key']
                    && hash_equals((string) $locked->dispatch_payload_hash, $payloadHash)) {
                    $this->evaluateTransferAlerts($from, $to, $ingredientIds);

                    return $locked->load('lines.allocations');
                }
                throw ValidationException::withMessages(['transfer' => 'Only an approved transfer can be dispatched.']);
            }
            $locked->forceFill([
                'status' => 'in_transit',
                'dispatched_by_membership_id' => $actor->id,
                'dispatched_at' => now(),
                'dispatch_idempotency_key' => $attrs['idempotency_key'],
                'dispatch_payload_hash' => $payloadHash,
                'version' => $locked->version + 1,
            ])->save();
            $this->evaluateTransferAlerts($from, $to, $ingredientIds);

            return $locked->load('lines.allocations');
        });
    }

    /**
     * Receive an in-transit transfer at the destination (plan
     * 4.5): one destination batch per allocation, batch value
     * equal to the preserved allocated paisa, carrying source
     * cost/expiry and the source_batch_id identity link, with
     * transfer_in movements per batch. Stock that expired in
     * transit is received as expired physical stock (value
     * preserved, never available). A retried receipt finds the
     * existing destination batches (unique
     * transfer_allocation_id) and creates nothing twice.
     *
     * @param  array{idempotency_key: string, reason?: string}  $attrs
     */
    public function receiveStockTransfer(TenantMembership $actor, StockTransfer $transfer, array $attrs): StockTransfer
    {
        [$from, $to] = $this->transferBranches($transfer);
        $this->assertTransferActor($actor, $to);
        $reason = trim((string) ($attrs['reason'] ?? '')) ?: 'transfer';
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$transfer->id, $reason], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $from, $to, $transfer, $reason, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($from->tenant_id, $attrs['idempotency_key'], 'transfer_receive', $payloadHash);
            $ingredientIds = $this->transferIngredientIds($transfer);
            $this->lockTransferGates($from, $to, $ingredientIds);

            $locked = StockTransfer::withoutTenantScope()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'in_transit') {
                if ($locked->receive_idempotency_key === $attrs['idempotency_key']
                    && hash_equals((string) $locked->receive_payload_hash, $payloadHash)) {
                    $this->evaluateTransferAlerts($from, $to, $ingredientIds);

                    return $locked->load('lines.allocations');
                }
                throw ValidationException::withMessages(['transfer' => 'Only an in-transit transfer can be received.']);
            }

            // A clock-only expiry crossing at the destination
            // since the last evaluation opens its alert before
            // the arriving stock can mask it. This pre-check
            // alone is not enough — destination stock can also
            // expire after it, while a destination batch insert
            // waits — so the paired excluding/including
            // evaluations after the inserts re-check at one
            // instant, like a receipt.
            foreach ($ingredientIds as $ingredientId) {
                $this->evaluateLowStockAlert($to, $ingredientId);
            }

            $lines = StockTransferLine::withoutTenantScope()
                ->where('stock_transfer_id', $locked->id)
                ->orderBy('ingredient_id')
                ->lockForUpdate()
                ->get();
            $tz = $this->branchTimezone($to);
            $createdBatchIds = [];
            foreach ($lines as $line) {
                $allocations = StockTransferAllocation::withoutTenantScope()
                    ->where('stock_transfer_line_id', $line->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                foreach ($allocations as $allocation) {
                    $existing = StockBatch::withoutTenantScope()
                        ->where('transfer_allocation_id', $allocation->id)
                        ->first();
                    if ($existing !== null) {
                        if ($allocation->destination_batch_id === null) {
                            $allocation->forceFill(['destination_batch_id' => $existing->id])->save();
                        }

                        continue;
                    }
                    $unknownCost = $allocation->allocated_value_paisa === null;
                    $probe = new StockBatch([
                        'expiry_date' => $allocation->expiry_date?->format('Y-m-d'),
                        'expires_at' => $allocation->expires_at,
                        'status' => 'active',
                    ]);
                    $batch = StockBatch::create([
                        'tenant_id' => $from->tenant_id,
                        'branch_id' => $to->id,
                        'ingredient_id' => $line->ingredient_id,
                        'received_at' => CarbonImmutable::now('UTC'),
                        'expiry_date' => $allocation->expiry_date?->format('Y-m-d'),
                        'expires_at' => $allocation->expires_at,
                        'quantity_milli' => $allocation->quantity_milli,
                        'remaining_milli' => $allocation->quantity_milli,
                        'allocated_milli' => 0,
                        'unit_cost_micro' => $allocation->unit_cost_micro ?? 0,
                        'batch_value_paisa' => $allocation->allocated_value_paisa ?? 0,
                        'allocated_value_paisa' => 0,
                        'source_type' => $unknownCost ? 'transfer_unknown_cost' : 'transfer',
                        'source_id' => $locked->id,
                        'source_batch_id' => $allocation->source_batch_id,
                        'transfer_allocation_id' => $allocation->id,
                        'status' => $this->isExpired($probe, $tz) ? 'expired' : 'active',
                    ]);
                    StockMovement::create([
                        'tenant_id' => $from->tenant_id,
                        'branch_id' => $to->id,
                        'ingredient_id' => $line->ingredient_id,
                        'batch_id' => $batch->id,
                        'type' => 'transfer_in',
                        'quantity_milli' => $allocation->quantity_milli,
                        'cost_paisa' => $allocation->allocated_value_paisa,
                        'reference_type' => 'stock_transfer',
                        'reference_id' => $locked->id,
                        'actor_membership_id' => $actor->id,
                        'business_date' => BusinessDate::forBranch($to),
                        'reason' => $reason,
                        'created_at' => now(),
                    ]);
                    $allocation->forceFill(['destination_batch_id' => $batch->id])->save();
                    $createdBatchIds[$line->ingredient_id][] = $batch->id;
                }
            }

            // Excluding then including the batches this receipt
            // created, both at one instant: an expiry crossing
            // at the destination during the inserts opens its
            // alert on the excluding evaluation before the
            // including evaluation closes it again — or leaves
            // it open when the arriving stock lands exactly on
            // the point. All created batches are excluded, not
            // just one allocation's.
            foreach ($ingredientIds as $ingredientId) {
                $instant = CarbonImmutable::now('UTC');
                $this->evaluateLowStockAlert($to, $ingredientId, $createdBatchIds[$ingredientId] ?? [], $instant);
                $this->evaluateLowStockAlert($to, $ingredientId, null, $instant);
            }

            $locked->forceFill([
                'status' => 'received',
                'received_by_membership_id' => $actor->id,
                'received_at' => now(),
                'receive_idempotency_key' => $attrs['idempotency_key'],
                'receive_payload_hash' => $payloadHash,
                'version' => $locked->version + 1,
            ])->save();
            $this->evaluateTransferAlerts($from, $to, $ingredientIds);

            return $locked->load('lines.allocations');
        });
    }

    /**
     * Cancel a transfer before receipt. Requested: nothing
     * moved. Approved/in-transit: allocations reverse back
     * onto their source batches (remaining restored,
     * transfer_in reversal movements at the source), so tenant
     * value is preserved. The batch returns to its cumulative
     * valuation position: allocated value is recomputed for
     * the reduced allocated quantity, because subtracting the
     * originally allocated paisa would strand the rounding an
     * intervening consumption absorbed and misvalue the
     * restored stock. Classification stays exact, though:
     * the reversal carries the originally allocated paisa so
     * the transfer pair nets to zero at tenant level (plan
     * 4.5), and the rounding delta between that figure and
     * the value actually returned is reclassified by a
     * separate zero-quantity valuation_adjustment movement —
     * it belongs to consumption expense, not to transfers,
     * and booking it on the transfer_in would create phantom
     * transfer income/loss and misstate expense. A received
     * transfer cannot cancel — send a return transfer
     * instead.
     *
     * @param  array{idempotency_key: string, reason?: string}  $attrs
     */
    public function cancelStockTransfer(TenantMembership $actor, StockTransfer $transfer, array $attrs): StockTransfer
    {
        [$from, $to] = $this->transferBranches($transfer);
        $this->assertTransferActor($actor, $from);
        $reason = trim((string) ($attrs['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A cancellation reason is required.']);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$transfer->id, $reason], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $from, $to, $transfer, $reason, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($from->tenant_id, $attrs['idempotency_key'], 'transfer_cancel', $payloadHash);
            $ingredientIds = $this->transferIngredientIds($transfer);
            $this->lockTransferGates($from, $to, $ingredientIds);

            $locked = StockTransfer::withoutTenantScope()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'cancelled') {
                if ($locked->cancel_idempotency_key === $attrs['idempotency_key']
                    && hash_equals((string) $locked->cancel_payload_hash, $payloadHash)) {
                    $this->evaluateTransferAlerts($from, $to, $ingredientIds);

                    return $locked->load('lines.allocations');
                }
                throw ValidationException::withMessages(['transfer' => 'This transfer is already cancelled.']);
            }
            if ($locked->status === 'received') {
                throw ValidationException::withMessages(['transfer' => 'A received transfer cannot be cancelled; send a return transfer.']);
            }

            if (in_array($locked->status, ['approved', 'in_transit'], true)) {
                // Record any clock-only expiry crossing at the
                // source before the restored stock masks it.
                // Like receipt, the pre-check alone is not
                // enough — source stock can expire after it,
                // while the reversal waits — so paired
                // excluding/including evaluations follow the
                // restore at one instant.
                foreach ($ingredientIds as $ingredientId) {
                    $this->evaluateLowStockAlert($from, $ingredientId);
                }
                $lines = StockTransferLine::withoutTenantScope()
                    ->where('stock_transfer_id', $locked->id)
                    ->orderBy('ingredient_id')
                    ->lockForUpdate()
                    ->get();
                $tz = $this->branchTimezone($from);
                $restored = [];
                foreach ($lines as $line) {
                    $allocations = StockTransferAllocation::withoutTenantScope()
                        ->where('stock_transfer_line_id', $line->id)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    foreach ($allocations as $allocation) {
                        $batch = StockBatch::withoutTenantScope()
                            ->whereKey($allocation->source_batch_id)
                            ->lockForUpdate()
                            ->firstOrFail();
                        $allocatedAfter = bcsub((string) $batch->allocated_milli, (string) $allocation->quantity_milli);
                        if ($allocation->allocated_value_paisa === null) {
                            // Unknown cost stays unknown: no
                            // value returns, allocated value
                            // (zero on an unknown-cost batch)
                            // is untouched, and there is no
                            // rounding delta to reclassify.
                            $reversalValue = null;
                            $roundingDelta = 0;
                            $allocatedValueAfter = $batch->allocated_value_paisa;
                        } else {
                            // Restore the cumulative position
                            // (allocated value = round_half_up(
                            // allocated x batch value / batch
                            // quantity)) instead of subtracting
                            // the originally allocated paisa:
                            // intervening consumption may have
                            // absorbed the rounding this
                            // allocation skipped (or the
                            // reverse), and subtracting the
                            // original figure strands that
                            // paisa in allocated value. But the
                            // reversal movement itself carries
                            // the originally allocated paisa, so
                            // transfer_out + transfer_in net to
                            // zero; the delta between the value
                            // actually returned at the restored
                            // position and the original figure
                            // is consumption-expense rounding
                            // and is posted separately below.
                            $allocatedValueAfter = self::cumulativeValuePaisa($batch, $allocatedAfter);
                            $reversalValue = $allocation->allocated_value_paisa;
                            $roundingDelta = ($batch->allocated_value_paisa - $allocatedValueAfter) - $reversalValue;
                        }
                        StockMovement::create([
                            'tenant_id' => $from->tenant_id,
                            'branch_id' => $from->id,
                            'ingredient_id' => $line->ingredient_id,
                            'batch_id' => $batch->id,
                            'type' => 'transfer_in',
                            'quantity_milli' => $allocation->quantity_milli,
                            'cost_paisa' => $reversalValue,
                            'reference_type' => 'stock_transfer',
                            'reference_id' => $locked->id,
                            'actor_membership_id' => $actor->id,
                            'business_date' => BusinessDate::forBranch($from),
                            'reason' => $reason,
                            'created_at' => now(),
                        ]);
                        if ($roundingDelta !== 0) {
                            // Zero quantity: no stock moves.
                            // This only reclassifies the
                            // rounding paisa between transfer
                            // value (netted above) and the
                            // consumption expense that absorbed
                            // it, so expense and the batch's
                            // cumulative allocated value both
                            // reconcile exactly.
                            StockMovement::create([
                                'tenant_id' => $from->tenant_id,
                                'branch_id' => $from->id,
                                'ingredient_id' => $line->ingredient_id,
                                'batch_id' => $batch->id,
                                'type' => 'valuation_adjustment',
                                'quantity_milli' => 0,
                                'cost_paisa' => $roundingDelta,
                                'reference_type' => 'stock_transfer',
                                'reference_id' => $locked->id,
                                'actor_membership_id' => $actor->id,
                                'business_date' => BusinessDate::forBranch($from),
                                'reason' => 'transfer_cancel_rounding',
                                'created_at' => now(),
                            ]);
                        }
                        $remaining = self::toInt(bcadd((string) $batch->remaining_milli, (string) $allocation->quantity_milli));
                        $batch->forceFill([
                            'remaining_milli' => $remaining,
                            'allocated_milli' => self::toInt($allocatedAfter),
                            'allocated_value_paisa' => $allocatedValueAfter,
                            'status' => $this->isExpired($batch, $tz) ? 'expired' : 'active',
                            'version' => $batch->version + 1,
                        ])->save();
                        $restored[$line->ingredient_id][] = [$batch, $allocation->quantity_milli];
                    }
                }

                // Excluding then including the restored
                // quantity, both at one instant: an expiry
                // crossing at the source during the reversal
                // opens its alert on the excluding evaluation
                // before the including evaluation closes it
                // again — or leaves it open exactly on the
                // point. Only restored quantity that is
                // actually available at the instant is
                // excluded; restored expired stock never
                // counted toward availability.
                foreach ($ingredientIds as $ingredientId) {
                    $instant = CarbonImmutable::now('UTC');
                    $excludeMilli = '0';
                    foreach ($restored[$ingredientId] ?? [] as [$batch, $quantityMilli]) {
                        if ($batch->status === 'active' && ! $this->isExpired($batch, $tz, $instant)) {
                            $excludeMilli = bcadd($excludeMilli, (string) $quantityMilli);
                        }
                    }
                    $this->evaluateLowStockAlert($from, $ingredientId, null, $instant, $excludeMilli);
                    $this->evaluateLowStockAlert($from, $ingredientId, null, $instant);
                }
            }

            $locked->forceFill([
                'status' => 'cancelled',
                'cancelled_by_membership_id' => $actor->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'cancel_idempotency_key' => $attrs['idempotency_key'],
                'cancel_payload_hash' => $payloadHash,
                'version' => $locked->version + 1,
            ])->save();
            $this->evaluateTransferAlerts($from, $to, $ingredientIds);

            return $locked->load('lines.allocations');
        });
    }

    /**
     * Create a supplier (plan 5.1, P3-03a). Tenant-wide:
     * purchasing.orders.manage (owner/manager). Idempotent
     * per tenant key.
     *
     * @param  array{name: string, contact?: string|null, idempotency_key: string}  $attrs
     */
    public function createSupplier(TenantMembership $actor, array $attrs): Supplier
    {
        if (! RolePermissions::allows($actor, 'purchasing.orders.manage')) {
            throw new AuthorizationException('You cannot manage suppliers.');
        }
        $name = trim($attrs['name']);
        $contact = trim((string) ($attrs['contact'] ?? '')) ?: null;
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Supplier name is required.']);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$name, $contact], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $name, $contact, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($actor->tenant_id, $attrs['idempotency_key'], 'supplier_create', $payloadHash);
            $replay = Supplier::withoutTenantScope()
                ->where('tenant_id', $actor->tenant_id)
                ->where('idempotency_key', $attrs['idempotency_key'])
                ->first();
            if ($replay !== null) {
                if (! hash_equals((string) $replay->payload_hash, $payloadHash)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different supplier.']);
                }

                return $replay;
            }

            return Supplier::create([
                'tenant_id' => $actor->tenant_id,
                'name' => $name,
                'contact' => $contact,
                'is_active' => true,
                'idempotency_key' => $attrs['idempotency_key'],
                'payload_hash' => $payloadHash,
            ]);
        });
    }

    /** Activate/deactivate a supplier; inactive takes no new orders. Naturally idempotent. */
    public function setSupplierActive(TenantMembership $actor, Supplier $supplier, bool $active): Supplier
    {
        if ($actor->tenant_id !== $supplier->tenant_id
            || ! RolePermissions::allows($actor, 'purchasing.orders.manage')) {
            throw new AuthorizationException('You cannot manage suppliers.');
        }

        return DB::transaction(function () use ($supplier, $active) {
            $locked = Supplier::withoutTenantScope()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill(['is_active' => $active])->save();

            return $locked;
        });
    }

    /**
     * Create a draft purchase order with immutable unit-price
     * snapshots (plan 5.1). Draft moves no stock. The line
     * value is the valuation boundary: round-half-up of
     * ordered_milli x unit_price_micro / 10^9, bcmath exact.
     * Idempotent per tenant key; (supplier, invoice) unique.
     *
     * @param  list<array{ingredient_id: int, ordered_milli: int, unit_price_micro: int}>  $lines
     * @param  array{idempotency_key: string, supplier_invoice_no?: string|null}  $attrs
     */
    public function createPurchaseOrder(TenantMembership $actor, Branch $branch, Supplier $supplier, array $lines, array $attrs): PurchaseOrder
    {
        $this->assertPurchasingActor($actor, $branch, 'purchasing.orders.manage');
        if ($supplier->tenant_id !== $branch->tenant_id) {
            throw ValidationException::withMessages(['supplier' => 'Supplier belongs to another restaurant.']);
        }
        $normalised = [];
        foreach ($lines as $line) {
            $ingredientId = $line['ingredient_id'];
            $orderedMilli = $line['ordered_milli'];
            $unitPriceMicro = $line['unit_price_micro'];
            if ($ingredientId <= 0 || $orderedMilli <= 0 || $unitPriceMicro < 0
                || isset($normalised[$ingredientId])) {
                throw ValidationException::withMessages([
                    'lines' => 'Each ingredient needs one line with a positive quantity and a non-negative unit price.',
                ]);
            }
            $normalised[$ingredientId] = [$orderedMilli, $unitPriceMicro];
        }
        if ($normalised === []) {
            throw ValidationException::withMessages(['lines' => 'Choose at least one ingredient to order.']);
        }
        ksort($normalised);
        $ingredients = Ingredient::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->whereIn('id', array_keys($normalised))
            ->get();
        if ($ingredients->count() !== count($normalised)) {
            throw ValidationException::withMessages(['lines' => 'An ingredient belongs to another restaurant.']);
        }
        // Ingredient/supplier activity is checked inside the
        // transaction after the replay lookup: an exact retry
        // returns the original draft even if either was
        // deactivated since (plan 10.5, manual-receipt rule).
        $invoiceNo = trim((string) ($attrs['supplier_invoice_no'] ?? '')) ?: null;
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode(
            [$branch->id, $supplier->id, $normalised, $invoiceNo], JSON_THROW_ON_ERROR,
        ));

        try {
            return DB::transaction(function () use ($actor, $branch, $supplier, $normalised, $invoiceNo, $attrs, $payloadHash) {
                $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'purchase_order_create', $payloadHash);
                // Supplier lock serialises invoice claims and
                // active checks against concurrent orders.
                $lockedSupplier = Supplier::withoutTenantScope()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
                $replay = PurchaseOrder::withoutTenantScope()
                    ->where('tenant_id', $branch->tenant_id)
                    ->where('create_idempotency_key', $attrs['idempotency_key'])
                    ->first();
                if ($replay !== null) {
                    if (! hash_equals((string) $replay->create_payload_hash, $payloadHash)) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different purchase order.']);
                    }

                    return $replay->load('lines');
                }
                if (! $lockedSupplier->is_active) {
                    throw ValidationException::withMessages(['supplier' => 'This supplier is inactive and cannot take new orders.']);
                }
                $lockedIngredients = Ingredient::withoutTenantScope()
                    ->where('tenant_id', $branch->tenant_id)
                    ->whereIn('id', array_keys($normalised))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                if ($lockedIngredients->count() !== count($normalised)
                    || $lockedIngredients->contains(fn (Ingredient $i) => ! $i->is_active)) {
                    throw ValidationException::withMessages(['lines' => 'An ingredient is inactive; reactivate it before ordering.']);
                }
                if ($invoiceNo !== null && PurchaseOrder::withoutTenantScope()
                    ->where('supplier_id', $supplier->id)
                    ->where('supplier_invoice_no', $invoiceNo)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'supplier_invoice_no' => 'This supplier invoice is already on another purchase order.',
                    ]);
                }
                $po = PurchaseOrder::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'supplier_id' => $supplier->id,
                    'status' => 'draft',
                    'supplier_invoice_no' => $invoiceNo,
                    'created_by_membership_id' => $actor->id,
                    'create_idempotency_key' => $attrs['idempotency_key'],
                    'create_payload_hash' => $payloadHash,
                ]);
                foreach ($normalised as $ingredientId => [$orderedMilli, $unitPriceMicro]) {
                    PurchaseOrderLine::create([
                        'tenant_id' => $branch->tenant_id,
                        'purchase_order_id' => $po->id,
                        'ingredient_id' => $ingredientId,
                        'ordered_milli' => $orderedMilli,
                        'unit_price_micro' => $unitPriceMicro,
                        'line_value_paisa' => self::toInt(self::roundHalfUpDiv(
                            bcmul((string) $orderedMilli, (string) $unitPriceMicro),
                            '1000000000',
                        )),
                    ]);
                }

                return $po->load('lines');
            });
        } catch (QueryException $e) {
            $replay = PurchaseOrder::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('create_idempotency_key', $attrs['idempotency_key'])
                ->first();
            if ($replay !== null && hash_equals((string) $replay->create_payload_hash, $payloadHash)) {
                return $replay->load('lines');
            }
            throw $e;
        }
    }

    /**
     * Place a draft purchase order (draft -> ordered). The
     * supplier must still be active. Idempotent per tenant key.
     *
     * @param  array{idempotency_key: string}  $attrs
     */
    public function orderPurchaseOrder(TenantMembership $actor, PurchaseOrder $po, array $attrs): PurchaseOrder
    {
        $branch = Branch::withoutTenantScope()->findOrFail($po->branch_id);
        $this->assertPurchasingActor($actor, $branch, 'purchasing.orders.manage');
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$po->id], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $branch, $po, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'purchase_order_order', $payloadHash);
            $supplier = Supplier::withoutTenantScope()->whereKey($po->supplier_id)->lockForUpdate()->firstOrFail();
            $locked = PurchaseOrder::withoutTenantScope()->whereKey($po->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                if ($locked->order_idempotency_key === $attrs['idempotency_key']
                    && hash_equals((string) $locked->order_payload_hash, $payloadHash)) {
                    return $locked->load('lines');
                }
                throw ValidationException::withMessages(['purchase_order' => 'Only a draft purchase order can be placed.']);
            }
            if (! $supplier->is_active) {
                throw ValidationException::withMessages(['supplier' => 'This supplier is inactive and cannot take new orders.']);
            }
            // Ingredient activity is re-checked at ordering,
            // like the supplier's: either may have been
            // deactivated while the order sat in draft. The
            // replay path above returns before these checks.
            $ingredientIds = PurchaseOrderLine::withoutTenantScope()
                ->where('purchase_order_id', $locked->id)
                ->orderBy('ingredient_id')
                ->pluck('ingredient_id');
            $ingredients = Ingredient::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->whereIn('id', $ingredientIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($ingredients->count() !== $ingredientIds->count()
                || $ingredients->contains(fn (Ingredient $i) => ! $i->is_active)) {
                throw ValidationException::withMessages(['lines' => 'An ingredient is inactive; reactivate it before ordering.']);
            }
            $locked->forceFill([
                'status' => 'ordered',
                'ordered_by_membership_id' => $actor->id,
                'ordered_at' => now(),
                'order_idempotency_key' => $attrs['idempotency_key'],
                'order_payload_hash' => $payloadHash,
                'version' => $locked->version + 1,
            ])->save();

            return $locked->load('lines');
        });
    }

    /**
     * Cancel a draft/ordered purchase order with no receipts.
     * Once anything has been received the order stands —
     * returns (P3-03b) handle unwanted stock. Idempotent.
     *
     * @param  array{idempotency_key: string, reason?: string}  $attrs
     */
    public function cancelPurchaseOrder(TenantMembership $actor, PurchaseOrder $po, array $attrs): PurchaseOrder
    {
        $branch = Branch::withoutTenantScope()->findOrFail($po->branch_id);
        $this->assertPurchasingActor($actor, $branch, 'purchasing.orders.manage');
        $reason = trim((string) ($attrs['reason'] ?? '')) ?: 'cancelled';
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([$po->id, $reason], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $branch, $po, $reason, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'purchase_order_cancel', $payloadHash);
            $locked = PurchaseOrder::withoutTenantScope()->whereKey($po->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'cancelled'
                && $locked->cancel_idempotency_key === $attrs['idempotency_key']
                && hash_equals((string) $locked->cancel_payload_hash, $payloadHash)) {
                return $locked->load('lines');
            }
            if (! in_array($locked->status, ['draft', 'ordered'], true)) {
                throw ValidationException::withMessages([
                    'purchase_order' => 'Only a draft or ordered purchase order with no receipts can be cancelled.',
                ]);
            }
            // Credit applied against this order's payable is
            // spent against a purchase that must still happen:
            // cancelling would strand the application on a
            // payable that no longer exists. Reverse the
            // application first. The order lock serialises
            // this check against a concurrent application.
            if (bccomp($this->netAppliedCreditPaisa($locked), '0') > 0) {
                throw ValidationException::withMessages([
                    'purchase_order' => 'Supplier credit is applied against this order; reverse the application before cancelling.',
                ]);
            }
            $locked->forceFill([
                'status' => 'cancelled',
                'cancelled_by_membership_id' => $actor->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'cancel_idempotency_key' => $attrs['idempotency_key'],
                'cancel_payload_hash' => $payloadHash,
                'version' => $locked->version + 1,
            ])->save();

            return $locked->load('lines');
        });
    }

    /**
     * Record a (partial) goods receipt against an ordered PO
     * (plan 5.2). Accepted quantity creates one batch per line
     * at cumulative proportional value against the immutable
     * line snapshot, with a receipt movement, price-history
     * row and paired low-stock evaluation like a manual
     * receipt. Damaged quantity never enters stock; it grants
     * supplier credit valued from the same snapshot (no batch
     * exists for it). Over-receipt beyond the tenant tolerance
     * (purchasing.over_receipt_tolerance_bp, default 0% per
     * ADR-0012) rejects the whole receipt unchanged. A
     * replacement delivery after damage fills the accepted
     * quantity: capacity is ordered minus cumulative accepted.
     * PO status derives from cumulative accepted quantities.
     * Idempotent per tenant key; the same delivery submitted
     * twice returns the original receipt.
     *
     * Lock order: registry claim -> ingredient gates ->
     * supplier -> purchase order -> PO lines.
     *
     * @param  list<array{purchase_order_line_id: int, accepted_milli?: int, damaged_milli?: int, expiry_date?: string|null, expires_at?: string|null}>  $lines
     * @param  array{idempotency_key: string, supplier_invoice_no?: string|null, received_at?: string|null}  $attrs
     */
    public function receivePurchaseOrder(TenantMembership $actor, PurchaseOrder $po, array $lines, array $attrs): GoodsReceipt
    {
        $branch = Branch::withoutTenantScope()->findOrFail($po->branch_id);
        $this->assertPurchasingActor($actor, $branch, 'purchasing.receipts.record');
        $tz = $this->branchTimezone($branch);

        $poLines = PurchaseOrderLine::withoutTenantScope()
            ->where('purchase_order_id', $po->id)
            ->get()
            ->keyBy('id');
        $normalised = [];
        foreach ($lines as $line) {
            $lineId = $line['purchase_order_line_id'];
            $accepted = (int) ($line['accepted_milli'] ?? 0);
            $damaged = (int) ($line['damaged_milli'] ?? 0);
            if (! $poLines->has($lineId) || isset($normalised[$lineId])
                || $accepted < 0 || $damaged < 0 || $accepted + $damaged <= 0) {
                throw ValidationException::withMessages([
                    'lines' => 'Each receipt line must name one order line with a positive delivered quantity.',
                ]);
            }
            $expiryDate = $line['expiry_date'] ?? null;
            if ($expiryDate !== null && CarbonImmutable::createFromFormat('Y-m-d', $expiryDate)?->format('Y-m-d') !== $expiryDate) {
                throw ValidationException::withMessages(['expiry_date' => 'Expiry date must be a valid Y-m-d date.']);
            }
            $expiresAt = isset($line['expires_at'])
                ? CarbonImmutable::parse($line['expires_at'])->setTimezone('UTC')
                : null;
            if ($expiresAt !== null && $expiryDate === null) {
                $expiryDate = $expiresAt->setTimezone($tz)->toDateString();
            }
            $normalised[$lineId] = [
                'accepted_milli' => $accepted,
                'damaged_milli' => $damaged,
                'expiry_date' => $expiryDate,
                'expires_at' => $expiresAt,
            ];
        }
        if ($normalised === []) {
            throw ValidationException::withMessages(['lines' => 'Choose at least one order line to receive.']);
        }
        ksort($normalised);
        $ingredientIds = collect($normalised)->keys()
            ->map(fn (int $lineId) => (int) $poLines[$lineId]->ingredient_id)
            ->all();
        $invoiceNo = trim((string) ($attrs['supplier_invoice_no'] ?? '')) ?: null;
        $receivedAt = isset($attrs['received_at'])
            ? CarbonImmutable::parse($attrs['received_at'])->setTimezone('UTC')
            : CarbonImmutable::now('UTC');
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode([
            $po->id,
            collect($normalised)->map(fn (array $l) => [
                $l['accepted_milli'], $l['damaged_milli'], $l['expiry_date'],
                $l['expires_at']?->toIso8601String(),
            ])->all(),
            $invoiceNo,
            isset($attrs['received_at']) ? $receivedAt->toIso8601String() : null,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($actor, $branch, $po, $normalised, $ingredientIds, $invoiceNo, $receivedAt, $attrs, $payloadHash, $tz) {
                $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'goods_receipt', $payloadHash);
                $this->lockIngredientGates($branch->tenant_id, $branch->id, $ingredientIds);
                Supplier::withoutTenantScope()->whereKey($po->supplier_id)->lockForUpdate()->firstOrFail();
                $locked = PurchaseOrder::withoutTenantScope()->whereKey($po->id)->lockForUpdate()->firstOrFail();

                $replay = GoodsReceipt::withoutTenantScope()
                    ->where('tenant_id', $branch->tenant_id)
                    ->where('idempotency_key', $attrs['idempotency_key'])
                    ->first();
                if ($replay !== null) {
                    if (! hash_equals((string) $replay->payload_hash, $payloadHash)) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different goods receipt.']);
                    }
                    foreach ($ingredientIds as $ingredientId) {
                        $this->evaluateLowStockAlert($branch, $ingredientId);
                    }

                    return $replay->load('lines');
                }
                if (! in_array($locked->status, ['ordered', 'partially_received'], true)) {
                    throw ValidationException::withMessages([
                        'purchase_order' => 'Only an ordered purchase order can receive goods.',
                    ]);
                }
                if ($invoiceNo !== null) {
                    if ($locked->supplier_invoice_no !== null && $locked->supplier_invoice_no !== $invoiceNo) {
                        throw ValidationException::withMessages([
                            'supplier_invoice_no' => 'This delivery invoice does not match the purchase order invoice.',
                        ]);
                    }
                    if (PurchaseOrder::withoutTenantScope()
                        ->where('supplier_id', $locked->supplier_id)
                        ->where('supplier_invoice_no', $invoiceNo)
                        ->whereKeyNot($locked->id)
                        ->exists()) {
                        throw ValidationException::withMessages([
                            'supplier_invoice_no' => 'This supplier invoice is already on another purchase order.',
                        ]);
                    }
                }

                $lockedLines = PurchaseOrderLine::withoutTenantScope()
                    ->where('purchase_order_id', $locked->id)
                    ->orderBy('ingredient_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $toleranceBp = min(10_000, $this->inventorySetting(
                    $branch, 'purchasing.over_receipt_tolerance_bp', 0,
                ));

                // Plan every line before posting any: an
                // over-receipt on one line rejects the whole
                // delivery unchanged.
                $plans = [];
                foreach ($normalised as $lineId => $input) {
                    $line = $lockedLines[$lineId];
                    $allowed = bcadd((string) $line->ordered_milli, bcdiv(
                        bcmul((string) $line->ordered_milli, (string) $toleranceBp), '10000', 0,
                    ));
                    $capacity = bcsub($allowed, (string) $line->received_milli);
                    $delivered = bcadd((string) $input['accepted_milli'], (string) $input['damaged_milli']);
                    if (bccomp($delivered, $capacity) > 0) {
                        throw ValidationException::withMessages([
                            'lines' => 'Delivered quantity exceeds the ordered quantity beyond the over-receipt tolerance.',
                        ]);
                    }
                    if ($input['accepted_milli'] > 0) {
                        $this->assertNotExpired($input['expiry_date'], $input['expires_at'], $tz);
                    }
                    $plans[$lineId] = [
                        'line' => $line,
                        'input' => $input,
                        'accepted_value' => self::cumulativeLineValue($line, $line->received_milli + $input['accepted_milli'])
                            - self::cumulativeLineValue($line, $line->received_milli),
                        'damaged_credit' => self::cumulativeLineValue($line, $line->damaged_milli + $input['damaged_milli'])
                            - self::cumulativeLineValue($line, $line->damaged_milli),
                    ];
                }

                // Pre-receipt evaluation so a clock-only expiry
                // crossing opens its alert before arriving stock
                // can mask it (paired post evaluations below).
                foreach ($ingredientIds as $ingredientId) {
                    $this->evaluateLowStockAlert($branch, $ingredientId);
                }

                if ($invoiceNo !== null && $locked->supplier_invoice_no === null) {
                    $locked->forceFill(['supplier_invoice_no' => $invoiceNo])->save();
                }
                $receipt = GoodsReceipt::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'purchase_order_id' => $locked->id,
                    'supplier_id' => $locked->supplier_id,
                    'received_by_membership_id' => $actor->id,
                    'received_at' => $receivedAt,
                    'supplier_invoice_no' => $invoiceNo ?? $locked->supplier_invoice_no,
                    'idempotency_key' => $attrs['idempotency_key'],
                    'payload_hash' => $payloadHash,
                ]);

                $createdBatchIds = [];
                foreach ($plans as $plan) {
                    $line = $plan['line'];
                    $input = $plan['input'];
                    $batch = null;
                    if ($input['accepted_milli'] > 0) {
                        $batch = StockBatch::create([
                            'tenant_id' => $branch->tenant_id,
                            'branch_id' => $branch->id,
                            'ingredient_id' => $line->ingredient_id,
                            'received_at' => $receivedAt,
                            'expiry_date' => $input['expiry_date'],
                            'expires_at' => $input['expires_at'],
                            'quantity_milli' => $input['accepted_milli'],
                            'remaining_milli' => $input['accepted_milli'],
                            'allocated_milli' => 0,
                            'unit_cost_micro' => self::unitCostMicro($input['accepted_milli'], $plan['accepted_value']),
                            'batch_value_paisa' => $plan['accepted_value'],
                            'allocated_value_paisa' => 0,
                            'source_type' => 'purchase',
                            'status' => 'active',
                        ]);
                        $createdBatchIds[$line->ingredient_id][] = $batch->id;
                        StockMovement::create([
                            'tenant_id' => $branch->tenant_id,
                            'branch_id' => $branch->id,
                            'ingredient_id' => $line->ingredient_id,
                            'batch_id' => $batch->id,
                            'type' => 'receipt',
                            'quantity_milli' => $input['accepted_milli'],
                            'cost_paisa' => $plan['accepted_value'],
                            'reference_type' => 'goods_receipt',
                            'reference_id' => $receipt->id,
                            'actor_membership_id' => $actor->id,
                            'business_date' => BusinessDate::forBranch($branch),
                            'reason' => 'purchase',
                            'created_at' => now(),
                        ]);
                        PurchasePriceHistory::create([
                            'tenant_id' => $branch->tenant_id,
                            'ingredient_id' => $line->ingredient_id,
                            'supplier_id' => $locked->supplier_id,
                            'unit_cost_micro' => $line->unit_price_micro,
                            'effective_at' => $receivedAt,
                            'goods_receipt_id' => $receipt->id,
                        ]);
                    }
                    $receiptLine = GoodsReceiptLine::create([
                        'tenant_id' => $branch->tenant_id,
                        'goods_receipt_id' => $receipt->id,
                        'purchase_order_line_id' => $line->id,
                        'received_milli' => $input['accepted_milli'] + $input['damaged_milli'],
                        'accepted_milli' => $input['accepted_milli'],
                        'damaged_milli' => $input['damaged_milli'],
                        'accepted_value_paisa' => $plan['accepted_value'],
                        'damaged_credit_paisa' => $plan['damaged_credit'],
                        'batch_id' => $batch?->id,
                    ]);
                    if ($batch !== null) {
                        $batch->forceFill(['source_id' => $receiptLine->id])->save();
                    }
                    if ($plan['damaged_credit'] > 0) {
                        SupplierCreditLedgerEntry::create([
                            'tenant_id' => $branch->tenant_id,
                            'supplier_id' => $locked->supplier_id,
                            'entry_type' => 'credit_grant',
                            'amount_paisa' => $plan['damaged_credit'],
                            'source_type' => 'goods_receipt_line',
                            'source_id' => $receiptLine->id,
                            'actor_membership_id' => $actor->id,
                            'idempotency_key' => 'internal:damaged-credit:goods-receipt-line:'.$receiptLine->id,
                            'payload_hash' => hash('sha256', json_encode(
                                [$receiptLine->id, $plan['damaged_credit']], JSON_THROW_ON_ERROR,
                            )),
                        ]);
                    }
                    $line->forceFill([
                        'received_milli' => $line->received_milli + $input['accepted_milli'],
                        'damaged_milli' => $line->damaged_milli + $input['damaged_milli'],
                    ])->save();
                }

                $allReceived = $lockedLines->every(
                    fn (PurchaseOrderLine $l) => $l->received_milli >= $l->ordered_milli,
                );
                $locked->forceFill([
                    'status' => $allReceived ? 'received' : 'partially_received',
                    'version' => $locked->version + 1,
                ])->save();

                // Paired excluding/including evaluations at one
                // instant, like a manual receipt: expiry during
                // the insert wait cannot be masked.
                $evaluationInstant = CarbonImmutable::now('UTC');
                foreach ($ingredientIds as $ingredientId) {
                    $this->evaluateLowStockAlert(
                        $branch, $ingredientId, $createdBatchIds[$ingredientId] ?? null, $evaluationInstant,
                    );
                    $this->evaluateLowStockAlert($branch, $ingredientId, null, $evaluationInstant);
                }

                return $receipt->load('lines');
            });
        } catch (QueryException $e) {
            $replay = GoodsReceipt::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('idempotency_key', $attrs['idempotency_key'])
                ->first();
            if ($replay !== null && hash_equals((string) $replay->payload_hash, $payloadHash)) {
                return $replay->load('lines');
            }
            throw $e;
        }
    }

    /**
     * Record a supplier return against one goods receipt line
     * (plan 5.2, P3-03b). The on-hand part of the receipt batch
     * leaves by a `return` movement; the already-consumed part
     * (deduction/waste/spoilage/shortage-resolution outflows,
     * net of earlier consumed returns) records a zero-quantity
     * valuation-adjustment cost variance instead of touching
     * consumed allocations. Stock that left another way —
     * transferred to another branch, count-missing — is not
     * returnable here: the physical stock is elsewhere or the
     * variance already stands. The whole return grants supplier
     * credit at the batch's cumulative proportional value
     * (cumulative returned quantity against batch value, so
     * partial returns reconcile to the paisa); the physical
     * movement carries the batch cumulative take cost and the
     * variance movement absorbs any rounding difference, so
     * movement costs always sum to the credit granted.
     * Idempotent per tenant key.
     *
     * Lock order: registry claim -> ingredient gate -> supplier
     * -> purchase order -> PO line -> batch (the receipt order,
     * so a return serialises against receipts and consumption).
     *
     * @param  array{quantity_milli: int, reason: string, debit_reference?: string|null, idempotency_key: string}  $attrs
     */
    public function recordSupplierReturn(TenantMembership $actor, GoodsReceiptLine $receiptLine, array $attrs): SupplierReturn
    {
        $receipt = GoodsReceipt::withoutTenantScope()->findOrFail($receiptLine->goods_receipt_id);
        $po = PurchaseOrder::withoutTenantScope()->findOrFail($receipt->purchase_order_id);
        $branch = Branch::withoutTenantScope()->findOrFail($po->branch_id);
        $this->assertPurchasingActor($actor, $branch, 'purchasing.orders.manage');
        $poLine = PurchaseOrderLine::withoutTenantScope()->findOrFail($receiptLine->purchase_order_line_id);
        $quantityMilli = (int) $attrs['quantity_milli'];
        $reason = trim((string) $attrs['reason']);
        $debitReference = trim((string) ($attrs['debit_reference'] ?? '')) ?: null;
        if ($quantityMilli <= 0 || $reason === '') {
            throw ValidationException::withMessages([
                'quantity_milli' => 'A supplier return needs a positive quantity and a reason.',
            ]);
        }
        if ($receiptLine->batch_id === null || $receiptLine->accepted_milli <= 0) {
            throw ValidationException::withMessages([
                'goods_receipt_line' => 'Only accepted stock can be returned; damaged goods already granted credit.',
            ]);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode(
            [$receiptLine->id, $quantityMilli, $reason, $debitReference], JSON_THROW_ON_ERROR,
        ));

        return DB::transaction(function () use ($actor, $branch, $po, $poLine, $receiptLine, $quantityMilli, $reason, $debitReference, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'supplier_return', $payloadHash);
            $this->lockIngredientGates($branch->tenant_id, $branch->id, [$poLine->ingredient_id]);
            Supplier::withoutTenantScope()->whereKey($po->supplier_id)->lockForUpdate()->firstOrFail();
            $lockedPo = PurchaseOrder::withoutTenantScope()->whereKey($po->id)->lockForUpdate()->firstOrFail();
            $lockedLine = PurchaseOrderLine::withoutTenantScope()->whereKey($poLine->id)->lockForUpdate()->firstOrFail();

            $replay = SupplierReturn::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('idempotency_key', $attrs['idempotency_key'])
                ->first();
            if ($replay !== null) {
                if (! hash_equals((string) $replay->payload_hash, $payloadHash)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different supplier return.']);
                }
                $this->evaluateLowStockAlert($branch, $lockedLine->ingredient_id);

                return $replay;
            }

            $batch = StockBatch::withoutTenantScope()->whereKey($receiptLine->batch_id)->lockForUpdate()->firstOrFail();
            $priorReturns = SupplierReturn::withoutTenantScope()
                ->where('goods_receipt_line_id', $receiptLine->id)
                ->get(['quantity_milli', 'consumed_milli']);
            $priorReturned = '0';
            $priorConsumed = '0';
            foreach ($priorReturns as $prior) {
                $priorReturned = bcadd($priorReturned, (string) $prior->quantity_milli);
                $priorConsumed = bcadd($priorConsumed, (string) $prior->consumed_milli);
            }
            if (bccomp(bcadd($priorReturned, (string) $quantityMilli), (string) $receiptLine->accepted_milli) > 0) {
                throw ValidationException::withMessages([
                    'quantity_milli' => 'Return quantity exceeds the accepted quantity not already returned.',
                ]);
            }

            // Consumed = real consumption outflows of this
            // batch, net of consumed quantity already returned.
            // Transfers out and count-missing stock are neither
            // on hand nor consumed, so they cap the return.
            $consumedOut = '0';
            $outflows = StockMovement::withoutTenantScope()
                ->where('batch_id', $batch->id)
                ->whereIn('type', ['deduction', 'waste', 'spoilage', 'shortage_resolution'])
                ->get(['quantity_milli']);
            foreach ($outflows as $outflow) {
                if ($outflow->quantity_milli < 0) {
                    $consumedOut = bcadd($consumedOut, bcsub('0', (string) $outflow->quantity_milli));
                }
            }
            $availableConsumed = bcsub($consumedOut, $priorConsumed);
            if (bccomp($availableConsumed, '0') < 0) {
                $availableConsumed = '0';
            }
            $physicalMilli = min($quantityMilli, $batch->remaining_milli);
            $consumedMilli = $quantityMilli - $physicalMilli;
            if (bccomp((string) $consumedMilli, $availableConsumed) > 0) {
                throw ValidationException::withMessages([
                    'quantity_milli' => 'Part of this stock is neither on hand nor consumed (transferred or count-missing) and cannot be returned from this branch.',
                ]);
            }

            $creditAmount = self::cumulativeValuePaisa($batch, bcadd($priorReturned, (string) $quantityMilli))
                - self::cumulativeValuePaisa($batch, $priorReturned);
            $physicalValue = $physicalMilli > 0
                ? self::cumulativeAllocationCost($batch, $physicalMilli)
                : 0;
            $varianceValue = $creditAmount - $physicalValue;

            $return = SupplierReturn::create([
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->id,
                'supplier_id' => $lockedPo->supplier_id,
                'goods_receipt_line_id' => $receiptLine->id,
                'purchase_order_line_id' => $lockedLine->id,
                'batch_id' => $batch->id,
                'quantity_milli' => $quantityMilli,
                'physical_milli' => $physicalMilli,
                'consumed_milli' => $consumedMilli,
                'credit_amount_paisa' => $creditAmount,
                'physical_value_paisa' => $physicalValue,
                'variance_value_paisa' => $varianceValue,
                'reason' => $reason,
                'status' => 'credited',
                'debit_reference' => $debitReference,
                'recorded_by_membership_id' => $actor->id,
                'returned_at' => now(),
                'idempotency_key' => $attrs['idempotency_key'],
                'payload_hash' => $payloadHash,
            ]);

            $groupId = (string) Str::uuid();
            $base = [
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->id,
                'ingredient_id' => $lockedLine->ingredient_id,
                'batch_id' => $batch->id,
                'reference_type' => 'supplier_return',
                'reference_id' => $return->id,
                'actor_membership_id' => $actor->id,
                'business_date' => BusinessDate::forBranch($branch),
                'movement_group_id' => $groupId,
                'created_at' => now(),
            ];
            if ($physicalMilli > 0) {
                StockMovement::create(array_merge($base, [
                    'type' => 'return',
                    'quantity_milli' => -$physicalMilli,
                    'cost_paisa' => -$physicalValue,
                    'reason' => $reason,
                ]));
                $remaining = $batch->remaining_milli - $physicalMilli;
                $batch->forceFill([
                    'remaining_milli' => $remaining,
                    'allocated_milli' => self::toInt(bcadd((string) $batch->allocated_milli, (string) $physicalMilli)),
                    'allocated_value_paisa' => self::toInt(bcadd((string) $batch->allocated_value_paisa, (string) $physicalValue)),
                    'status' => $remaining === 0 ? 'depleted' : $batch->status,
                    'version' => $batch->version + 1,
                ])->save();
            }
            if ($varianceValue !== 0) {
                StockMovement::create(array_merge($base, [
                    'type' => 'valuation_adjustment',
                    'quantity_milli' => 0,
                    'cost_paisa' => -$varianceValue,
                    'reason' => 'supplier_return_consumed',
                ]));
            }
            SupplierCreditLedgerEntry::create([
                'tenant_id' => $branch->tenant_id,
                'supplier_id' => $lockedPo->supplier_id,
                'entry_type' => 'credit_grant',
                'amount_paisa' => $creditAmount,
                'source_type' => 'supplier_return',
                'source_id' => $return->id,
                'reason' => $reason,
                'actor_membership_id' => $actor->id,
                'idempotency_key' => 'internal:supplier-return-credit:'.$return->id,
                'payload_hash' => hash('sha256', json_encode(
                    [$return->id, $creditAmount], JSON_THROW_ON_ERROR,
                )),
            ]);
            $lockedLine->forceFill([
                'returned_milli' => self::toInt(bcadd((string) $lockedLine->returned_milli, (string) $quantityMilli)),
            ])->save();
            $lockedPo->forceFill(['version' => $lockedPo->version + 1])->save();
            $this->evaluateLowStockAlert($branch, $lockedLine->ingredient_id);

            return $return;
        });
    }

    /**
     * Apply supplier credit against a purchase order payable
     * (plan 5.2). The payable is never caller-declared: it is
     * an ordered (or partly/fully received) purchase order of
     * the supplier, and its amount is derived from the order's
     * immutable line snapshots — the gross purchase value the
     * credit settles part of. Cumulative net applications
     * against that order (applications minus their reversals)
     * can never exceed the derived payable, and no application
     * can exceed the outstanding credit. The supplier row lock
     * serialises every credit mutation and the order lock
     * serialises against cancellation, so concurrent
     * applications cannot both spend one balance or one
     * payable, and an order carrying net applied credit cannot
     * be cancelled out from under it. Idempotent per tenant
     * key; an exact replay returns the original entry even if
     * the order has since been cancelled after a reversal.
     *
     * @param  array{amount_paisa: int, reason?: string|null, idempotency_key: string}  $attrs
     */
    public function applySupplierCredit(TenantMembership $actor, PurchaseOrder $payableOrder, array $attrs): SupplierCreditLedgerEntry
    {
        $branch = Branch::withoutTenantScope()->findOrFail($payableOrder->branch_id);
        $this->assertPurchasingActor($actor, $branch, 'purchasing.orders.manage');
        $amount = (int) $attrs['amount_paisa'];
        $reason = trim((string) ($attrs['reason'] ?? '')) ?: null;
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount_paisa' => 'Credit application needs a positive amount.',
            ]);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode(
            [$payableOrder->id, $payableOrder->supplier_id, $amount, $reason], JSON_THROW_ON_ERROR,
        ));

        return DB::transaction(function () use ($actor, $branch, $payableOrder, $amount, $reason, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($branch->tenant_id, $attrs['idempotency_key'], 'supplier_credit_apply', $payloadHash);
            $supplier = Supplier::withoutTenantScope()->whereKey($payableOrder->supplier_id)->lockForUpdate()->firstOrFail();
            $locked = PurchaseOrder::withoutTenantScope()->whereKey($payableOrder->id)->lockForUpdate()->firstOrFail();

            $replay = SupplierCreditLedgerEntry::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('idempotency_key', $attrs['idempotency_key'])
                ->first();
            if ($replay !== null) {
                if (! hash_equals((string) $replay->payload_hash, $payloadHash)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different credit application.']);
                }

                return $replay;
            }
            if (! in_array($locked->status, ['ordered', 'partially_received', 'received'], true)) {
                throw ValidationException::withMessages([
                    'purchase_order' => 'Only an ordered purchase order is a payable credit can settle.',
                ]);
            }
            if ($amount > $this->supplierCreditBalancePaisa($supplier)) {
                throw ValidationException::withMessages([
                    'amount_paisa' => 'Credit application exceeds the outstanding supplier credit.',
                ]);
            }
            $payableAmount = $this->purchaseOrderPayablePaisa($locked);
            if ($payableAmount <= 0
                || bccomp(bcadd($this->netAppliedCreditPaisa($locked), (string) $amount), (string) $payableAmount) > 0) {
                throw ValidationException::withMessages([
                    'amount_paisa' => 'Credit application exceeds the purchase order payable amount.',
                ]);
            }

            return SupplierCreditLedgerEntry::create([
                'tenant_id' => $branch->tenant_id,
                'supplier_id' => $locked->supplier_id,
                'entry_type' => 'credit_applied',
                'amount_paisa' => $amount,
                'source_type' => 'purchase_order',
                'source_id' => $locked->id,
                'payable_reference' => $locked->supplier_invoice_no ?? 'PO-'.$locked->id,
                'payable_amount_paisa' => $payableAmount,
                'reason' => $reason,
                'actor_membership_id' => $actor->id,
                'idempotency_key' => $attrs['idempotency_key'],
                'payload_hash' => $payloadHash,
            ]);
        });
    }

    /** Gross payable of a purchase order: its immutable line snapshot total. */
    private function purchaseOrderPayablePaisa(PurchaseOrder $po): int
    {
        $total = '0';
        foreach (PurchaseOrderLine::withoutTenantScope()
            ->where('purchase_order_id', $po->id)->get(['line_value_paisa']) as $line) {
            $total = bcadd($total, (string) $line->line_value_paisa);
        }

        return self::toInt($total);
    }

    /**
     * Net credit applied against one purchase order payable:
     * applications sourced to the order minus reversals of
     * those applications, as a bcmath string.
     */
    private function netAppliedCreditPaisa(PurchaseOrder $po): string
    {
        $applications = SupplierCreditLedgerEntry::withoutTenantScope()
            ->where('tenant_id', $po->tenant_id)
            ->where('supplier_id', $po->supplier_id)
            ->where('entry_type', 'credit_applied')
            ->where('source_type', 'purchase_order')
            ->where('source_id', $po->id)
            ->get(['id', 'amount_paisa']);
        $net = '0';
        foreach ($applications as $application) {
            $net = bcadd($net, (string) $application->amount_paisa);
        }
        if ($applications->isNotEmpty()) {
            foreach (SupplierCreditLedgerEntry::withoutTenantScope()
                ->where('entry_type', 'credit_reversed')
                ->whereIn('reversal_of_id', $applications->pluck('id'))
                ->get(['amount_paisa']) as $reversal) {
                $net = bcsub($net, (string) $reversal->amount_paisa);
            }
        }

        return $net;
    }

    /**
     * Reverse a credit grant or application by a new ledger
     * entry (plan 5.2) — issued history is never edited.
     * Partial reversal is allowed up to the unreversed
     * remainder; amount defaults to that remainder. Reversing
     * an application restores outstanding credit and payable
     * capacity; reversing a grant subtracts and can never push
     * the outstanding balance below zero while part of the
     * credit is already applied. A reversal cannot itself be
     * reversed — post a fresh application/grant instead.
     * Branch-assigned actors act only on entries sourced from
     * their branch (damaged grant: its receipt, return grant:
     * its return, application: its payable order), exactly
     * like applying credit; the check runs before the replay
     * lookup so another branch cannot replay a reversal key
     * to read the entry back. Idempotent per tenant key.
     *
     * @param  array{amount_paisa?: int|null, reason: string, idempotency_key: string}  $attrs
     */
    public function reverseSupplierCredit(TenantMembership $actor, SupplierCreditLedgerEntry $entry, array $attrs): SupplierCreditLedgerEntry
    {
        $branch = $this->supplierCreditEntryBranch($entry);
        if ($branch !== null) {
            $this->assertPurchasingActor($actor, $branch, 'purchasing.orders.manage');
        } elseif ($actor->tenant_id !== $entry->tenant_id
            || $actor->branch_id !== null
            || ! RolePermissions::allows($actor, 'purchasing.orders.manage')) {
            // No resolvable source branch (unknown or missing
            // source evidence): branch-assigned actors fail
            // closed; tenant-wide purchasing staff keep the
            // tenant-level authority the balance itself has.
            throw new AuthorizationException('You cannot reverse supplier credit.');
        }
        $requestedAmount = isset($attrs['amount_paisa']) ? (int) $attrs['amount_paisa'] : null;
        $reason = trim((string) $attrs['reason']);
        if (($requestedAmount !== null && $requestedAmount <= 0) || $reason === '') {
            throw ValidationException::withMessages([
                'amount_paisa' => 'Credit reversal needs a positive amount and a reason.',
            ]);
        }
        $this->assertExternalIdempotencyKey($attrs['idempotency_key']);
        $payloadHash = hash('sha256', json_encode(
            [$entry->id, $requestedAmount, $reason], JSON_THROW_ON_ERROR,
        ));

        return DB::transaction(function () use ($actor, $entry, $requestedAmount, $reason, $attrs, $payloadHash) {
            $this->claimIdempotencyKey($entry->tenant_id, $attrs['idempotency_key'], 'supplier_credit_reverse', $payloadHash);
            $supplier = Supplier::withoutTenantScope()->whereKey($entry->supplier_id)->lockForUpdate()->firstOrFail();
            $locked = SupplierCreditLedgerEntry::withoutTenantScope()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            $replay = SupplierCreditLedgerEntry::withoutTenantScope()
                ->where('tenant_id', $entry->tenant_id)
                ->where('idempotency_key', $attrs['idempotency_key'])
                ->first();
            if ($replay !== null) {
                if (! hash_equals((string) $replay->payload_hash, $payloadHash)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different credit reversal.']);
                }

                return $replay;
            }
            if (! in_array($locked->entry_type, ['credit_grant', 'credit_applied'], true)) {
                throw ValidationException::withMessages([
                    'entry' => 'Only a credit grant or application can be reversed.',
                ]);
            }
            $reversed = '0';
            foreach (SupplierCreditLedgerEntry::withoutTenantScope()
                ->where('reversal_of_id', $locked->id)->get(['amount_paisa']) as $prior) {
                $reversed = bcadd($reversed, (string) $prior->amount_paisa);
            }
            $remaining = bcsub((string) $locked->amount_paisa, $reversed);
            $amount = $requestedAmount ?? self::toInt($remaining);
            if ($amount <= 0 || bccomp((string) $amount, $remaining) > 0) {
                throw ValidationException::withMessages([
                    'amount_paisa' => 'Credit reversal exceeds the unreversed remainder of this entry.',
                ]);
            }
            if ($locked->entry_type === 'credit_grant'
                && $amount > $this->supplierCreditBalancePaisa($supplier)) {
                throw ValidationException::withMessages([
                    'amount_paisa' => 'Reversing this grant would push outstanding credit below zero; reverse an application first.',
                ]);
            }

            return SupplierCreditLedgerEntry::create([
                'tenant_id' => $locked->tenant_id,
                'supplier_id' => $locked->supplier_id,
                'entry_type' => 'credit_reversed',
                'amount_paisa' => $amount,
                'source_type' => 'supplier_credit_ledger',
                'source_id' => $locked->id,
                'payable_reference' => $locked->payable_reference,
                'payable_amount_paisa' => $locked->payable_amount_paisa,
                'reversal_of_id' => $locked->id,
                'reason' => $reason,
                'actor_membership_id' => $actor->id,
                'idempotency_key' => $attrs['idempotency_key'],
                'payload_hash' => $payloadHash,
            ]);
        });
    }

    /**
     * Source branch of a credit ledger entry, for branch
     * authorisation of reversals: an application belongs to
     * its payable order's branch, a return grant to its
     * return's branch, a damaged grant to its receipt's
     * branch, and a reversal to the entry it reverses.
     * Null when the source evidence is unknown, missing or
     * belongs to another tenant — callers fail closed for
     * branch-assigned actors.
     */
    private function supplierCreditEntryBranch(SupplierCreditLedgerEntry $entry): ?Branch
    {
        $seen = [];
        $current = $entry;
        while ($current->entry_type === 'credit_reversed'
            && $current->reversal_of_id !== null
            && ! isset($seen[$current->id])) {
            $seen[$current->id] = true;
            $original = SupplierCreditLedgerEntry::withoutTenantScope()
                ->where('tenant_id', $entry->tenant_id)
                ->find($current->reversal_of_id);
            if ($original === null) {
                return null;
            }
            $current = $original;
        }
        if ($current->source_id === null) {
            return null;
        }
        $branchId = match ($current->source_type) {
            'purchase_order' => PurchaseOrder::withoutTenantScope()
                ->where('tenant_id', $entry->tenant_id)
                ->whereKey($current->source_id)->value('branch_id'),
            'supplier_return' => SupplierReturn::withoutTenantScope()
                ->where('tenant_id', $entry->tenant_id)
                ->whereKey($current->source_id)->value('branch_id'),
            'goods_receipt_line' => GoodsReceipt::withoutTenantScope()
                ->where('tenant_id', $entry->tenant_id)
                ->whereKey(GoodsReceiptLine::withoutTenantScope()
                    ->where('tenant_id', $entry->tenant_id)
                    ->whereKey($current->source_id)->value('goods_receipt_id'))
                ->value('branch_id'),
            default => null,
        };
        if ($branchId === null) {
            return null;
        }

        return Branch::withoutTenantScope()
            ->where('tenant_id', $entry->tenant_id)
            ->find($branchId);
    }

    /** Supplier credit balance derivable from the ledger (plan 5.2). */
    public function supplierCreditBalancePaisa(Supplier $supplier): int
    {
        $balance = '0';
        $entries = SupplierCreditLedgerEntry::withoutTenantScope()
            ->where('tenant_id', $supplier->tenant_id)
            ->where('supplier_id', $supplier->id)
            ->get(['id', 'entry_type', 'amount_paisa', 'reversal_of_id']);
        $typesById = $entries->pluck('entry_type', 'id');
        foreach ($entries as $entry) {
            // Grant adds, application subtracts, reversal takes
            // the opposite sign of the entry it reverses (an
            // orphan reversal with no recorded original is an
            // application reversal, the pre-P3-03b reading).
            $sign = match ($entry->entry_type) {
                'credit_applied' => -1,
                'credit_reversed' => ($typesById[$entry->reversal_of_id] ?? 'credit_applied') === 'credit_grant' ? -1 : 1,
                default => 1,
            };
            $balance = $sign < 0
                ? bcsub($balance, (string) $entry->amount_paisa)
                : bcadd($balance, (string) $entry->amount_paisa);
        }

        return self::toInt($balance);
    }

    /** Latest purchase unit price (micro-paisa) for an ingredient as of an instant, or null. */
    public function purchaseUnitPriceMicroAsOf(Ingredient $ingredient, string $at): ?int
    {
        $row = PurchasePriceHistory::withoutTenantScope()
            ->where('tenant_id', $ingredient->tenant_id)
            ->where('ingredient_id', $ingredient->id)
            ->where('effective_at', '<=', CarbonImmutable::parse($at)->setTimezone('UTC'))
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->first();

        return $row === null ? null : (int) $row->unit_cost_micro;
    }

    /**
     * Cumulative proportional value of a quantity against a PO
     * line snapshot: round_half_up(qty x line_value / ordered).
     * Accepted batches and damaged credits both draw on this,
     * so partial receipts reconcile to the line value exactly.
     */
    private static function cumulativeLineValue(PurchaseOrderLine $line, int $quantityMilli): int
    {
        return self::toInt(self::roundHalfUpDiv(
            bcmul((string) $quantityMilli, (string) $line->line_value_paisa),
            (string) $line->ordered_milli,
        ));
    }

    private function assertPurchasingActor(TenantMembership $actor, Branch $branch, string $ability): void
    {
        if ($actor->tenant_id !== $branch->tenant_id
            || ($actor->branch_id !== null && (int) $actor->branch_id !== (int) $branch->id)
            || ! RolePermissions::allows($actor, $ability)) {
            throw new AuthorizationException('You cannot manage purchasing for this branch.');
        }
    }

    /**
     * In-transit value of a transfer (plan 4.5): sum of
     * allocation values at source batch costs while approved/
     * in_transit, zero otherwise. Null when any allocation
     * cost is unknown — unknown is never reported as zero.
     */
    public function stockTransferInTransitValuePaisa(StockTransfer $transfer): ?int
    {
        if (! in_array($transfer->status, ['approved', 'in_transit'], true)) {
            return 0;
        }
        $total = '0';
        $allocations = StockTransferAllocation::withoutTenantScope()
            ->whereIn('stock_transfer_line_id', StockTransferLine::withoutTenantScope()
                ->where('stock_transfer_id', $transfer->id)
                ->pluck('id'))
            ->get(['allocated_value_paisa']);
        foreach ($allocations as $allocation) {
            if ($allocation->allocated_value_paisa === null) {
                return null;
            }
            $total = bcadd($total, (string) $allocation->allocated_value_paisa);
        }

        return self::toInt($total);
    }

    /** @return array{0: Branch, 1: Branch} */
    private function transferBranches(StockTransfer $transfer): array
    {
        return [
            Branch::withoutTenantScope()->findOrFail($transfer->from_branch_id),
            Branch::withoutTenantScope()->findOrFail($transfer->to_branch_id),
        ];
    }

    /**
     * Transfer authority: inventory.transfers.manage
     * (owner/manager), tenant-wide or assigned to the branch
     * the step acts on (source for request/approve/dispatch/
     * cancel, destination for receive).
     */
    private function assertTransferActor(TenantMembership $actor, Branch $branch): void
    {
        if ($actor->tenant_id !== $branch->tenant_id
            || ($actor->branch_id !== null && (int) $actor->branch_id !== (int) $branch->id)
            || ! RolePermissions::allows($actor, 'inventory.transfers.manage')) {
            throw new AuthorizationException('You cannot manage stock transfers for this branch.');
        }
    }

    /**
     * @param  array<int, int>  $linesMilliByIngredient
     * @return array<int, int>
     */
    private function normaliseTransferLines(array $linesMilliByIngredient): array
    {
        $lines = [];
        foreach ($linesMilliByIngredient as $ingredientId => $quantityMilli) {
            $lines[(int) $ingredientId] = (int) $quantityMilli;
        }
        ksort($lines);
        if ($lines === [] || array_key_exists(0, $lines)
            || in_array(true, array_map(fn (int $qty) => $qty <= 0, $lines), true)) {
            throw ValidationException::withMessages([
                'lines' => 'Choose at least one ingredient with a positive transfer quantity.',
            ]);
        }

        return $lines;
    }

    /** @return list<int> */
    private function transferIngredientIds(StockTransfer $transfer): array
    {
        return StockTransferLine::withoutTenantScope()
            ->where('stock_transfer_id', $transfer->id)
            ->pluck('ingredient_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Canonical gates for both branches, lower branch id first
     * (ingredient-id order within), so opposite-direction
     * transfers serialise instead of deadlocking and a transfer
     * never interleaves a serve/receipt decision at either end.
     *
     * @param  list<int>  $ingredientIds
     */
    private function lockTransferGates(Branch $from, Branch $to, array $ingredientIds): void
    {
        $branches = [$from, $to];
        usort($branches, fn (Branch $a, Branch $b) => $a->id <=> $b->id);
        foreach ($branches as $branch) {
            $this->lockIngredientGates($branch->tenant_id, $branch->id, $ingredientIds);
        }
    }

    /** @param  list<int>  $ingredientIds */
    private function evaluateTransferAlerts(Branch $from, Branch $to, array $ingredientIds): void
    {
        foreach ($ingredientIds as $ingredientId) {
            $this->evaluateLowStockAlert($from, $ingredientId);
            $this->evaluateLowStockAlert($to, $ingredientId);
        }
    }

    /** Unknown-cost provenance (count variance or transfer), never known zero. */
    private static function isUnknownCost(StockBatch $batch): bool
    {
        return in_array($batch->source_type, ['count_variance_unknown_cost', 'transfer_unknown_cost'], true);
    }

    /** Physical remaining across all batches (expired included), bcmath string. */
    private function remainingMilli(Branch $branch, int $ingredientId): string
    {
        $total = '0';
        $batches = StockBatch::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('ingredient_id', $ingredientId)
            ->get(['remaining_milli']);
        foreach ($batches as $batch) {
            $total = bcadd($total, (string) $batch->remaining_milli);
        }

        return $total;
    }

    /**
     * Signed physical movement quantity after a ledger
     * watermark, bcmath string. Shortage movements are
     * management estimates (plan 4.0) and batch-less zero
     * records move nothing; both are excluded.
     */
    private function physicalMovementMilli(Branch $branch, int $ingredientId, int $afterMovementId): string
    {
        $total = '0';
        $movements = StockMovement::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('ingredient_id', $ingredientId)
            ->where('id', '>', $afterMovementId)
            ->where('type', '!=', 'shortage')
            ->whereNotNull('batch_id')
            ->get(['quantity_milli']);
        foreach ($movements as $movement) {
            $total = bcadd($total, (string) $movement->quantity_milli);
        }

        return $total;
    }

    /**
     * Signed weighted-average value of a quantity at this
     * branch: remaining batch value over remaining quantity,
     * falling back to all historical batches when nothing
     * remains. Null when no cost basis exists at all — callers
     * must not silently treat unknown value as zero.
     */
    private function weightedAverageValuePaisa(Branch $branch, int $ingredientId, string $quantityMilli): ?int
    {
        if (bccomp($quantityMilli, '0') === 0) {
            return 0;
        }
        $batches = StockBatch::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('ingredient_id', $ingredientId)
            ->get(['quantity_milli', 'remaining_milli', 'batch_value_paisa', 'allocated_value_paisa', 'source_type']);
        $remainingQty = '0';
        $remainingValue = '0';
        $historicalQty = '0';
        $historicalValue = '0';
        foreach ($batches as $batch) {
            if (self::isUnknownCost($batch)) {
                // Unknown-cost provenance: its zero value is
                // not a cost basis and must not dilute or
                // become the weighted average.
                continue;
            }
            $remainingQty = bcadd($remainingQty, (string) $batch->remaining_milli);
            $remainingValue = bcadd($remainingValue, bcsub((string) $batch->batch_value_paisa, (string) $batch->allocated_value_paisa));
            $historicalQty = bcadd($historicalQty, (string) $batch->quantity_milli);
            $historicalValue = bcadd($historicalValue, (string) $batch->batch_value_paisa);
        }
        [$basisQty, $basisValue] = bccomp($remainingQty, '0') > 0
            ? [$remainingQty, $remainingValue]
            : [$historicalQty, $historicalValue];
        if (bccomp($basisQty, '0') <= 0 || bccomp($basisValue, '0') < 0) {
            return null;
        }
        $absQuantity = bccomp($quantityMilli, '0') < 0 ? bcsub('0', $quantityMilli) : $quantityMilli;
        $value = self::roundHalfUpDiv(bcmul($absQuantity, $basisValue), $basisQty);

        return self::toInt(bccomp($quantityMilli, '0') < 0 ? bcsub('0', $value) : $value);
    }

    /**
     * Lock physical batches for a negative count variance:
     * active and expired alike (expired stock is physical and
     * a short count may be exactly the expired quantity gone),
     * FEFO order so expired batches consume first.
     */
    private function lockedPhysicalCandidates(Branch $branch, int $ingredientId): Collection
    {
        $candidates = StockBatch::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('ingredient_id', $ingredientId)
            ->whereIn('status', ['active', 'expired'])
            ->where('remaining_milli', '>', 0)
            ->orderByRaw('expiry_date IS NULL')
            ->orderBy('expiry_date')
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(fn (StockBatch $batch) => $batch->remaining_milli > 0)
            ->values();

        return $this->sortFefo($branch, $candidates, expiredFirst: true);
    }

    /**
     * Stateful single-crossing evaluation (plan 4.3). Caller
     * must hold the ingredient gate inside a transaction, so
     * concurrent writers serialise and exactly one alert opens
     * per crossing (the partial unique index is the backstop).
     * Available = remaining on active, unexpired batches —
     * expired stock never counts. Opens strictly below the
     * point, closes strictly above it; exactly at the point
     * changes nothing. Open/close go to the outbox in the same
     * transaction, so a rolled-back movement alerts nobody.
     */
    /**
     * @param  int|list<int>|null  $excludeBatchIds  batches to
     *                                               leave out of availability (the just-arrived batches of
     *                                               a paired excluding/including evaluation)
     * @param  string|null  $subtractMilli  bcmath quantity to
     *                                      leave out of availability (restored quantity on an
     *                                      existing batch, which cannot be excluded by id)
     */
    private function evaluateLowStockAlert(Branch $branch, int $ingredientId, int|array|null $excludeBatchIds = null, ?CarbonImmutable $at = null, ?string $subtractMilli = null): void
    {
        $config = BranchIngredientReorderPoint::withoutTenantScope()
            ->where('branch_id', $branch->id)
            ->where('ingredient_id', $ingredientId)
            ->lockForUpdate()
            ->first();
        if ($config === null) {
            return;
        }

        $available = $this->availableMilli($branch, $ingredientId, $excludeBatchIds, $at);
        if ($subtractMilli !== null) {
            $available = bcsub($available, $subtractMilli);
            if (bccomp($available, '0') < 0) {
                $available = '0';
            }
        }
        $point = (string) $config->reorder_point_milli;

        if (bccomp($available, $point) < 0) {
            $open = StockAlert::withoutTenantScope()
                ->where('branch_id', $branch->id)
                ->where('ingredient_id', $ingredientId)
                ->where('status', 'open')
                ->lockForUpdate()
                ->exists();
            if (! $open) {
                $alert = StockAlert::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'ingredient_id' => $ingredientId,
                    'status' => 'open',
                    'reorder_point_milli' => $config->reorder_point_milli,
                    'opened_available_milli' => self::toInt($available),
                    'opened_at' => now(),
                ]);
                $this->outbox->record('inventory.low_stock.opened', 'stock_alert', $alert->id, [
                    'branch_id' => $branch->id,
                    'ingredient_id' => $ingredientId,
                    'reorder_point_milli' => $config->reorder_point_milli,
                    'available_milli' => self::toInt($available),
                ], $branch->tenant_id);
            }
        } elseif (bccomp($available, $point) > 0) {
            $this->closeOpenLowStockAlert($branch, $ingredientId, $config->reorder_point_milli, $available);
        }
    }

    /** Close the open alert, if any, with its outbox event. Gate held by caller. */
    private function closeOpenLowStockAlert(Branch $branch, int $ingredientId, ?int $reorderPointMilli, string $available): void
    {
        $open = StockAlert::withoutTenantScope()
            ->where('branch_id', $branch->id)
            ->where('ingredient_id', $ingredientId)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();
        if ($open === null) {
            return;
        }
        // $available is the caller's decision snapshot, never
        // recomputed here: closing can block on the alert row
        // while a batch expires, and a fresh-clock recompute
        // would record a closed_available at/below the point,
        // contradicting the above-point close decision.
        // Cap only the stored snapshot: availability beyond
        // int64 is still correctly "above the point" by bcmath.
        $snapshot = bccomp($available, (string) PHP_INT_MAX) > 0 ? PHP_INT_MAX : self::toInt($available);
        $open->forceFill([
            'status' => 'closed',
            'closed_available_milli' => $snapshot,
            'closed_at' => now(),
        ])->save();
        $this->outbox->record('inventory.low_stock.closed', 'stock_alert', $open->id, [
            'branch_id' => $branch->id,
            'ingredient_id' => $ingredientId,
            'reorder_point_milli' => $reorderPointMilli,
            'available_milli' => $snapshot,
        ], $branch->tenant_id);
    }

    /**
     * Available milli-units as a bcmath string: active,
     * unexpired batches only, optionally excluding batches
     * (the just-received batches, for paired crossing checks)
     * and evaluated at a caller-supplied instant so paired
     * excluding/including evaluations share one clock reading.
     *
     * @param  int|list<int>|null  $excludeBatchIds
     */
    private function availableMilli(Branch $branch, int $ingredientId, int|array|null $excludeBatchIds = null, ?CarbonImmutable $at = null): string
    {
        $tz = $this->branchTimezone($branch);
        // One instant for the query cutoff and every batch
        // re-check: separate clock reads could include a batch
        // in the query and exclude it in the filter (or the
        // reverse across branch midnight).
        $now = $at ?? CarbonImmutable::now('UTC');
        $branchToday = $now->setTimezone($tz)->toDateString();
        $available = '0';
        $batches = StockBatch::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('ingredient_id', $ingredientId)
            ->where('status', 'active')
            ->where('remaining_milli', '>', 0)
            ->when($excludeBatchIds !== null && $excludeBatchIds !== [], fn ($q) => $q->whereNotIn('id', (array) $excludeBatchIds))
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $branchToday))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->get(['remaining_milli', 'expiry_date', 'expires_at', 'status']);
        foreach ($batches as $batch) {
            if (! $this->isExpired($batch, $tz, $now)) {
                $available = bcadd($available, (string) $batch->remaining_milli);
            }
        }

        return $available;
    }

    private function assertBranchActor(TenantMembership $actor, Branch $branch, string $ability): void
    {
        if ($actor->tenant_id !== $branch->tenant_id
            || ($actor->branch_id !== null && (int) $actor->branch_id !== (int) $branch->id)
            || ! RolePermissions::allows($actor, $ability)) {
            throw new AuthorizationException('You cannot record inventory movements for this branch.');
        }
    }

    /**
     * Value authority (plan 11.2), checked on locked figures.
     * Thresholds are tenant-configurable settings (branch value
     * wins over tenant-wide), defaults BDT 500 / BDT 5,000.
     */
    private function assertWriteoffAuthority(TenantMembership $actor, Branch $branch, ?int $valuePaisa): void
    {
        if ($valuePaisa === null) {
            // Unknown value cannot be shown to sit under any
            // threshold or ceiling: owner only.
            if ($actor->role !== 'owner' || ! RolePermissions::allows($actor, 'inventory.writeoff')) {
                throw new AuthorizationException(
                    'This write-off has unknown cost and needs the owner.',
                );
            }

            return;
        }
        $threshold = $this->inventorySetting($branch, 'inventory.waste_threshold_paisa', self::WASTE_THRESHOLD_PAISA);
        $ceiling = max($threshold, $this->inventorySetting($branch, 'inventory.manager_writeoff_ceiling_paisa', self::MANAGER_WRITEOFF_CEILING_PAISA));
        if ($valuePaisa <= $threshold) {
            return;
        }
        if (! RolePermissions::allows($actor, 'inventory.writeoff')
            || ($actor->role !== 'owner' && $valuePaisa > $ceiling)) {
            throw new AuthorizationException(sprintf(
                'This write-off exceeds your authority: above BDT %s needs a manager, above BDT %s the owner.',
                number_format($threshold / 100, 2),
                number_format($ceiling / 100, 2),
            ));
        }
    }

    /** Non-negative integer paisa setting for a branch, or the default. */
    private function inventorySetting(Branch $branch, string $key, int $default): int
    {
        $setting = TenantSetting::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('key', $key)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))
            ->orderByRaw('branch_id IS NULL') // branch-specific first
            ->first();
        /** @var mixed $value */
        $value = $setting?->value;
        $value = is_array($value) && array_key_exists('v', $value) ? $value['v'] : $value;

        return is_int($value) && $value >= 0 ? $value : $default;
    }

    /**
     * Internal idempotency keys are reserved; external callers
     * cannot claim one. Serve deductions and the supplier
     * credit grants posted as a side effect of a receipt or
     * return generate their own keys — if a caller could claim
     * that namespace first, the grant insert would collide and
     * roll the whole receipt/return back. The pre-namespace
     * grant prefixes stay reserved too, so keys already issued
     * under them cannot be squatted either.
     */
    private function assertExternalIdempotencyKey(string $key): void
    {
        foreach (['serve:', 'internal:', 'damaged-credit:', 'supplier-return-credit:'] as $prefix) {
            if (str_starts_with($key, $prefix)) {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'This idempotency key prefix is reserved for internal operations.',
                ]);
            }
        }
    }

    /**
     * Claim a tenant idempotency key for one stock action in
     * the registry (plan 10.5). Same key + same action + same
     * payload is a replay; any other reuse — including a
     * different action — is a conflict and changes nothing.
     * insertOrIgnore waits out a concurrent claim, then the
     * re-read decides whose claim stands.
     */
    /** Claim a key; returns any outcome persisted by a prior attempt under it. */
    private function claimIdempotencyKey(int $tenantId, string $key, string $action, string $payloadHash): ?string
    {
        DB::table('stock_idempotency_keys')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'idempotency_key' => $key,
            'action' => $action,
            'payload_hash' => $payloadHash,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertIdempotencyKeyMatches($tenantId, $key, $action, $payloadHash);

        return StockIdempotencyKey::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $key)
            ->value('outcome');
    }

    /**
     * Persist a committed non-success outcome (re-review return,
     * separation denial) on its claim so a same-key retry
     * replays that outcome instead of re-deciding on changed
     * figures. Other failures throw inside their transaction,
     * rolling the claim back with everything else, so their
     * keys stay reusable — nothing committed, no outcome.
     */
    private function persistIdempotencyOutcome(int $tenantId, string $key, string $outcome): void
    {
        StockIdempotencyKey::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $key)
            ->update(['outcome' => $outcome, 'updated_at' => now()]);
    }

    private function assertIdempotencyKeyMatches(int $tenantId, string $key, string $action, string $payloadHash): void
    {
        $row = StockIdempotencyKey::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $key)
            ->first();
        if ($row !== null && ($row->action !== $action || ! hash_equals((string) $row->payload_hash, $payloadHash))) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This key was already used for a different inventory operation.',
            ]);
        }
    }

    private function isExpired(StockBatch $batch, string $tz, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now('UTC');
        if ($batch->expiry_date !== null
            && $batch->expiry_date->format('Y-m-d') < $now->setTimezone($tz)->toDateString()) {
            return true;
        }

        return $batch->expires_at !== null
            && ! CarbonImmutable::instance($batch->expires_at)->setTimezone('UTC')->gt($now);
    }

    /**
     * FEFO order by effective expiry instant, applied after
     * locking (callers hold the ingredient gate, so reordering
     * locked rows cannot invert against another writer).
     * Effective expiry is the earlier of expires_at and the
     * end of expiry_date in the branch timezone; no expiry
     * sorts last. Ordering by expiry_date alone consumed a
     * fresh batch before an already-expired one sharing the
     * same date, and ignored expires_at within a date.
     * With $expiredFirst (physical count variance), expired
     * batches — by status or by the clock — come first.
     *
     * @param  Collection<int, StockBatch>  $batches
     * @return Collection<int, StockBatch>
     */
    private function sortFefo(Branch $branch, Collection $batches, bool $expiredFirst = false): Collection
    {
        $tz = $this->branchTimezone($branch);
        $now = CarbonImmutable::now('UTC');
        $key = function (StockBatch $batch) use ($tz, $now, $expiredFirst): array {
            $instants = [];
            if ($batch->expires_at !== null) {
                $instants[] = CarbonImmutable::instance($batch->expires_at)->setTimezone('UTC')->getTimestamp();
            }
            if ($batch->expiry_date !== null) {
                $instants[] = CarbonImmutable::parse($batch->expiry_date->format('Y-m-d'), $tz)
                    ->endOfDay()->setTimezone('UTC')->getTimestamp();
            }
            $expired = $batch->status === 'expired' || $this->isExpired($batch, $tz, $now);

            return [
                $expiredFirst && $expired ? 0 : 1,
                $instants === [] ? PHP_INT_MAX : min($instants),
                CarbonImmutable::instance($batch->received_at)->setTimezone('UTC')->getTimestamp(),
                $batch->id,
            ];
        };

        return $batches->sortBy($key)->values();
    }

    /**
     * Lock FEFO candidate batches for one ingredient and drop
     * any that expired while waiting for the locks (plan 4.2).
     *
     * @return Collection<int, StockBatch>
     */
    private function lockedCandidates(Branch $branch, int $ingredientId): Collection
    {
        $tz = $this->branchTimezone($branch);
        $branchToday = CarbonImmutable::now($tz)->toDateString();
        $now = CarbonImmutable::now('UTC');

        $candidates = StockBatch::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('ingredient_id', $ingredientId)
            ->where('status', 'active')
            ->where('remaining_milli', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $branchToday))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByRaw('expiry_date IS NULL')
            ->orderBy('expiry_date')
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(fn (StockBatch $batch) => $batch->status === 'active'
                && $batch->remaining_milli > 0
                && ! $this->isExpired($batch, $tz))
            ->values();

        return $this->sortFefo($branch, $candidates);
    }

    /**
     * FEFO takes for a quantity, or null when candidates cannot
     * cover it. Costs use cumulative proportional rounding.
     *
     * @param  Collection<int, StockBatch>  $candidates
     * @return array{takes: list<array{batch: StockBatch, quantity_milli: int, cost_paisa: ?int}>, total_cost_paisa: ?int}|null
     */
    private function planConsumption(Collection $candidates, int $quantityMilli): ?array
    {
        $available = '0';
        foreach ($candidates as $batch) {
            $available = bcadd($available, (string) $batch->remaining_milli);
        }
        if (bccomp($available, (string) $quantityMilli) < 0) {
            return null;
        }
        $takes = [];
        $total = '0';
        $unknownCost = false;
        $uncovered = $quantityMilli;
        foreach ($candidates as $batch) {
            if ($uncovered === 0) {
                break;
            }
            $take = min($uncovered, $batch->remaining_milli);
            // Unknown-cost provenance: cost is null, never the
            // zero the batch carries, and the total is unknown.
            $cost = self::isUnknownCost($batch)
                ? null
                : self::cumulativeAllocationCost($batch, $take);
            $unknownCost = $unknownCost || $cost === null;
            $takes[] = ['batch' => $batch, 'quantity_milli' => $take, 'cost_paisa' => $cost];
            $total = bcadd($total, (string) ($cost ?? 0));
            $uncovered -= $take;
        }

        return ['takes' => $takes, 'total_cost_paisa' => $unknownCost ? null : self::toInt($total)];
    }

    /**
     * Post planned consumption: one negative movement per batch
     * and the batch figures updated under the held locks. The
     * idempotency key rides on the first movement only.
     *
     * @param  array<string, mixed>  $base
     * @param  array{takes: list<array{batch: StockBatch, quantity_milli: int, cost_paisa: ?int}>, total_cost_paisa: ?int}  $plan
     * @return Collection<int, StockMovement>
     */
    private function postConsumption(array $base, array $plan, string $idempotencyKey, string $payloadHash, ?int $allocationDeductionId = null): Collection
    {
        $movements = collect();
        foreach ($plan['takes'] as $index => $take) {
            $batch = $take['batch'];
            $movements->push(StockMovement::create(array_merge($base, [
                'batch_id' => $batch->id,
                'quantity_milli' => -$take['quantity_milli'],
                'cost_paisa' => $take['cost_paisa'] === null ? null : -$take['cost_paisa'],
                'idempotency_key' => $index === 0 ? $idempotencyKey : null,
                'payload_hash' => $index === 0 ? $payloadHash : null,
            ])));
            $batch->forceFill([
                'remaining_milli' => self::toInt(bcsub((string) $batch->remaining_milli, (string) $take['quantity_milli'])),
                'allocated_milli' => self::toInt(bcadd((string) $batch->allocated_milli, (string) $take['quantity_milli'])),
                'allocated_value_paisa' => self::toInt(bcadd((string) $batch->allocated_value_paisa, (string) ($take['cost_paisa'] ?? 0))),
                'status' => $batch->remaining_milli - $take['quantity_milli'] === 0 ? 'depleted' : 'active',
                'version' => $batch->version + 1,
            ])->save();

            if ($allocationDeductionId !== null) {
                // Late allocation (shortage resolution): the
                // deduction's allocation rows must reconcile to
                // its total cost, exactly like serve-time rows.
                // Unique (deduction, batch): a batch already
                // partly allocated to this deduction is topped up.
                $allocation = StockAllocation::withoutTenantScope()
                    ->where('deduction_id', $allocationDeductionId)
                    ->where('batch_id', $batch->id)
                    ->lockForUpdate()
                    ->first();
                if ($allocation === null) {
                    StockAllocation::create([
                        'tenant_id' => $base['tenant_id'],
                        'deduction_id' => $allocationDeductionId,
                        'batch_id' => $batch->id,
                        'ingredient_id' => $base['ingredient_id'],
                        'quantity_milli' => $take['quantity_milli'],
                        'cost_paisa' => $take['cost_paisa'],
                    ]);
                } else {
                    $allocation->forceFill([
                        'quantity_milli' => self::toInt(bcadd((string) $allocation->quantity_milli, (string) $take['quantity_milli'])),
                        'cost_paisa' => $allocation->cost_paisa === null || $take['cost_paisa'] === null
                            ? null
                            : self::toInt(bcadd((string) $allocation->cost_paisa, (string) $take['cost_paisa'])),
                    ])->save();
                }
            }
        }

        return $movements;
    }

    /**
     * Original movement group for an idempotency key, or null.
     * Same key + different payload is a conflict (plan 10.5).
     *
     * @return Collection<int, StockMovement>|null
     */
    private function movementGroupByKey(int $tenantId, string $key, string $payloadHash): ?Collection
    {
        $first = StockMovement::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $key)
            ->first();
        if ($first === null) {
            return null;
        }
        if (! hash_equals((string) $first->payload_hash, $payloadHash)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This key was already used for a different inventory movement.',
            ]);
        }
        if ($first->movement_group_id === null) {
            return collect([$first]);
        }

        return StockMovement::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('movement_group_id', $first->movement_group_id)
            ->orderBy('id')
            ->get();
    }

    private function assertNotExpired(?string $expiryDate, ?CarbonImmutable $expiresAt, string $tz): void
    {
        if ($expiryDate !== null && $expiryDate < CarbonImmutable::now($tz)->toDateString()) {
            throw ValidationException::withMessages(['expiry_date' => 'This batch is already expired in the branch timezone.']);
        }
        if ($expiresAt !== null && ! $expiresAt->isFuture()) {
            throw ValidationException::withMessages(['expires_at' => 'This batch is already expired.']);
        }
    }

    /**
     * Canonical per-(tenant, branch, ingredient) transaction
     * gates, always taken in ingredient-id order. Receipts take
     * their one ingredient's gate; serves take every required
     * ingredient's gate before reading batches. That makes the
     * serve decision serialisable against receipts: a receipt
     * either commits before the serve reads (and is fully
     * visible) or waits until the serve has decided.
     * PostgreSQL advisory xact locks; SQLite serialises writers
     * at the database level, so no gate is needed there.
     *
     * @param  array<int, int>  $ingredientIds
     */
    private function lockIngredientGates(int $tenantId, int $branchId, array $ingredientIds): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        $ids = array_values(array_unique($ingredientIds));
        sort($ids);
        foreach ($ids as $ingredientId) {
            DB::select(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                ["dinevara-stock:{$tenantId}:{$branchId}:{$ingredientId}"],
            );
        }
    }

    /**
     * Post (or return the existing) deduction for an order item
     * being served. MUST be called inside the fulfilment
     * transaction with the order item row already locked (plan
     * 3.2 lock order: order item -> deduction -> batches in
     * FEFO order -> movements), so serve + deduction commit or
     * roll back together. Strict mode is read fresh inside that
     * transaction; insufficient cover aborts the serve.
     *
     * Returns null for a historical item: already served with
     * no deduction row can only mean it was served before the
     * stock engine existed (a post-engine serve creates its
     * deduction in the same transaction), so a retry must be a
     * no-op and never deduct today's stock for yesterday's
     * serve.
     */
    public function postDeductionForServe(Order $order, OrderItem $item): ?StockDeduction
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('postDeductionForServe must run inside the fulfilment transaction with the order item locked.');
        }
        $branch = Branch::withoutTenantScope()->findOrFail($order->branch_id);
        $actor = app(TenantContext::class)->membership();
        $actorId = $actor !== null && $actor->tenant_id === $order->tenant_id ? $actor->id : null;

        $required = $item->recipe_version_id === null ? [] : $this->requiredQuantities($item);
        $payloadHash = hash('sha256', json_encode([
            $item->id, $item->recipe_version_id, $item->qty,
            $item->modifiers()->orderBy('modifier_id')->pluck('modifier_id')->all(),
        ], JSON_THROW_ON_ERROR));

        // Canonical order: registry claim -> ingredient gates
        // (ingredient-id order) -> deduction lock -> batches.
        // Taking the deduction lock before the gates inverted
        // against shortage resolution (gate -> deduction).
        $this->claimIdempotencyKey($order->tenant_id, 'serve:order-item:'.$item->id, 'serve_deduction', $payloadHash);
        $this->lockIngredientGates($order->tenant_id, $order->branch_id, array_keys($required));

        $existing = StockDeduction::withoutTenantScope()
            ->where('order_item_id', $item->id)
            ->lockForUpdate()
            ->first();
        if ($existing !== null) {
            return $existing;
        }
        if ($item->fulfilment_status === 'served') {
            return null; // historical pre-engine serve; see docblock
        }

        $deduction = StockDeduction::create([
            'tenant_id' => $order->tenant_id,
            'branch_id' => $order->branch_id,
            'order_item_id' => $item->id,
            'recipe_version_id' => $item->recipe_version_id,
            'status' => $item->recipe_version_id === null ? 'no_recipe' : 'pending',
            'total_cost_paisa' => 0,
            'idempotency_key' => 'serve:order-item:'.$item->id,
            'payload_hash' => $payloadHash,
            'actor_membership_id' => $actorId,
            'posted_at' => now(),
        ]);

        if ($item->recipe_version_id === null) {
            // Missing recipe (plan 2.2): sellable, cost unknown,
            // never silently zero-costed with allocations.
            return $deduction;
        }

        $tz = $this->branchTimezone($branch);
        $branchToday = CarbonImmutable::now($tz)->toDateString();
        $now = CarbonImmutable::now('UTC');

        // Lock every candidate batch first (ingredients in id
        // order, batches FEFO within — one global deterministic
        // order, so competing multi-ingredient serves cannot
        // deadlock), then decide strict/shortage on locked rows.
        $candidates = [];
        foreach (array_keys($required) as $ingredientId) {
            $candidates[$ingredientId] = StockBatch::withoutTenantScope()
                ->where('tenant_id', $order->tenant_id)
                ->where('branch_id', $order->branch_id)
                ->where('ingredient_id', $ingredientId)
                ->where('status', 'active')
                ->where('remaining_milli', '>', 0)
                // Expiry pre-filter (plan 4.2): expiry_date is
                // allocatable through the end of that
                // branch-local date; expires_at (stored UTC)
                // while the current instant is before it.
                // Independent of the business-day cutoff. This
                // cutoff is re-checked after the locks below.
                ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $branchToday))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                // FEFO: expiry ASC NULLS LAST, received_at, id.
                ->orderByRaw('expiry_date IS NULL')
                ->orderBy('expiry_date')
                ->orderBy('received_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        // Re-check expiry with a fresh clock now that every
        // batch lock is held: a batch may have expired while
        // this serve waited for a lock, and the pre-lock cutoff
        // above must not let it be consumed.
        $freshNow = CarbonImmutable::now('UTC');
        $freshBranchToday = CarbonImmutable::now($tz)->toDateString();
        foreach ($candidates as $ingredientId => $batches) {
            $candidates[$ingredientId] = $this->sortFefo($branch, $batches->filter(fn (StockBatch $batch) => $batch->status === 'active'
                && $batch->remaining_milli > 0
                && ($batch->expiry_date === null || $batch->expiry_date->format('Y-m-d') >= $freshBranchToday)
                && ($batch->expires_at === null || CarbonImmutable::instance($batch->expires_at)->setTimezone('UTC')->gt($freshNow))
            )->values());
        }

        $shortages = [];
        foreach ($required as $ingredientId => $quantityMilli) {
            // bcmath sum: several near-int64 batches must not
            // overflow into a float and corrupt the shortage.
            $available = '0';
            foreach ($candidates[$ingredientId] as $batch) {
                $available = bcadd($available, (string) $batch->remaining_milli);
            }
            if (bccomp($available, (string) $quantityMilli) < 0) {
                $shortages[$ingredientId] = self::toInt(bcsub((string) $quantityMilli, $available));
            }
        }

        // Strict mode read inside the deduction transaction
        // (plan 4.1): fresh row, not the caller's stale copy.
        $strict = (bool) Branch::withoutTenantScope()->whereKey($branch->id)->value('inventory_strict_mode');
        if ($strict && $shortages !== []) {
            throw ValidationException::withMessages([
                'stock' => 'Strict inventory: not enough stock to serve this item. Receive stock or turn strict mode off for this branch.',
            ]);
        }

        $totalCost = '0'; // bcmath: capped to int64 below
        $unknownCost = false;
        foreach ($required as $ingredientId => $quantityMilli) {
            $uncovered = $quantityMilli;
            foreach ($candidates[$ingredientId] as $batch) {
                if ($uncovered === 0) {
                    break;
                }
                $take = min($uncovered, $batch->remaining_milli);
                $cost = self::isUnknownCost($batch)
                    ? null
                    : self::cumulativeAllocationCost($batch, $take);
                $unknownCost = $unknownCost || $cost === null;

                StockAllocation::create([
                    'tenant_id' => $order->tenant_id,
                    'deduction_id' => $deduction->id,
                    'batch_id' => $batch->id,
                    'ingredient_id' => $ingredientId,
                    'quantity_milli' => $take,
                    'cost_paisa' => $cost,
                ]);
                StockMovement::create([
                    'tenant_id' => $order->tenant_id,
                    'branch_id' => $order->branch_id,
                    'ingredient_id' => $ingredientId,
                    'batch_id' => $batch->id,
                    'deduction_id' => $deduction->id,
                    'type' => 'deduction',
                    'quantity_milli' => -$take,
                    'cost_paisa' => $cost === null ? null : -$cost,
                    'reference_type' => 'order_item',
                    'reference_id' => $item->id,
                    'actor_membership_id' => $actorId,
                    'business_date' => BusinessDate::forBranch($branch),
                    'created_at' => now(),
                ]);

                $batch->forceFill([
                    'remaining_milli' => self::toInt(bcsub((string) $batch->remaining_milli, (string) $take)),
                    'allocated_milli' => self::toInt(bcadd((string) $batch->allocated_milli, (string) $take)),
                    'allocated_value_paisa' => self::toInt(bcadd((string) $batch->allocated_value_paisa, (string) ($cost ?? 0))),
                    'status' => $batch->remaining_milli - $take === 0 ? 'depleted' : 'active',
                    'version' => $batch->version + 1,
                ])->save();

                $totalCost = bcadd($totalCost, (string) ($cost ?? 0));
                $uncovered -= $take;
            }

            if ($uncovered > 0) {
                StockShortage::create([
                    'tenant_id' => $order->tenant_id,
                    'branch_id' => $order->branch_id,
                    'deduction_id' => $deduction->id,
                    'ingredient_id' => $ingredientId,
                    'quantity_milli' => $uncovered,
                    'status' => 'unresolved',
                ]);
                StockMovement::create([
                    'tenant_id' => $order->tenant_id,
                    'branch_id' => $order->branch_id,
                    'ingredient_id' => $ingredientId,
                    'batch_id' => null,
                    'deduction_id' => $deduction->id,
                    'type' => 'shortage',
                    'quantity_milli' => -$uncovered,
                    'cost_paisa' => null,
                    'reference_type' => 'order_item',
                    'reference_id' => $item->id,
                    'actor_membership_id' => $actorId,
                    'business_date' => BusinessDate::forBranch($branch),
                    'created_at' => now(),
                ]);
            }
        }

        $deduction->forceFill([
            'status' => $shortages === [] ? 'posted' : 'shortage',
            // Capped: a total beyond int64 throws here and the
            // whole serve transaction rolls back unchanged.
            'total_cost_paisa' => $unknownCost ? null : self::toInt($totalCost),
        ])->save();
        foreach (array_keys($required) as $ingredientId) {
            $this->evaluateLowStockAlert($branch, $ingredientId);
        }

        return $deduction;
    }

    /**
     * Required milli-units per ingredient for this order item:
     * recipe lines (wastage-adjusted, rounded up to the milli)
     * plus versioned modifier effects for the modifiers actually
     * selected, all scaled by item quantity. Effects net as
     * a signed sum per ingredient, clamped at zero once. Optional lines deduct like
     * any other line until order lines carry an optional-item
     * selection (theoretical cost sums all lines, plan 2.2).
     *
     * @return array<int, int> ingredient_id => quantity_milli (>0), id order
     */
    private function requiredQuantities(OrderItem $item): array
    {
        $version = RecipeVersion::withoutTenantScope()->findOrFail($item->recipe_version_id);
        // bcmath strings throughout: line sums and modifier
        // deltas are checked arithmetic, never PHP int/float.
        $required = [];

        $lines = RecipeVersionLine::withoutTenantScope()
            ->where('recipe_version_id', $version->id)
            ->orderBy('ingredient_id')
            ->get();
        foreach ($lines as $line) {
            // ceil(base * (10000 + bp) / 10000): base can be
            // large and floats are banned (plan 1.2).
            $base = bcmul((string) $line->quantity_milli, (string) $item->qty);
            $adjusted = self::ceilDiv(
                bcmul($base, (string) (10000 + $line->wastage_bp)),
                '10000',
            );
            $required[$line->ingredient_id] = bcadd($required[$line->ingredient_id] ?? '0', $adjusted);
        }

        $modifierIds = $item->modifiers()->pluck('modifier_id')->all();
        if ($modifierIds !== []) {
            $effects = ModifierRecipeEffect::withoutTenantScope()
                ->where('recipe_version_id', $version->id)
                ->whereIn('modifier_id', $modifierIds)
                ->orderBy('ingredient_id')
                ->orderBy('id')
                ->get();
            foreach ($effects as $effect) {
                // Signed sum, clamped once at the end: netting
                // must not depend on effect order (base 2,
                // remove 5, add 3 is 0, not max(0, 2-5)+3 = 3).
                $delta = bcmul((string) $effect->quantity_milli, (string) $item->qty);
                if ($effect->effect_type !== 'add') {
                    $delta = '-'.$delta;
                }
                $required[$effect->ingredient_id] = bcadd($required[$effect->ingredient_id] ?? '0', $delta);
            }
        }

        $result = [];
        foreach ($required as $ingredientId => $quantity) {
            if (bccomp($quantity, '0') > 0) {
                $result[$ingredientId] = self::toInt($quantity);
            }
        }
        ksort($result);

        return $result;
    }

    /**
     * Cumulative proportional rounding (plan 1.3): cost of this
     * allocation = round_half_up(cumulative_allocated x
     * batch_value / batch_quantity) - value already allocated.
     * bcmath throughout so Fixture E2-scale products cannot
     * overflow 64-bit.
     */
    public static function cumulativeAllocationCost(StockBatch $batch, int $takeMilli): int
    {
        if ($batch->quantity_milli <= 0 || $batch->batch_value_paisa < 0
            || $batch->allocated_milli < 0 || $batch->allocated_value_paisa < 0 || $takeMilli < 0) {
            throw ValidationException::withMessages(['quantity' => 'Inventory batch figures are invalid.']);
        }
        $cumulativeMilli = bcadd((string) $batch->allocated_milli, (string) $takeMilli);
        $cumulativeValue = (string) self::cumulativeValuePaisa($batch, $cumulativeMilli);

        $cost = bcsub($cumulativeValue, (string) $batch->allocated_value_paisa);
        if (bccomp($cost, '0') < 0) {
            // Already-allocated value above the cumulative
            // value is corrupt state; never emit negative cost.
            throw ValidationException::withMessages(['quantity' => 'Inventory batch valuation is inconsistent.']);
        }

        return self::toInt($cost);
    }

    /**
     * Cumulative allocated value at a given allocated quantity:
     * round_half_up(allocated x batch_value / batch_quantity).
     * The valuation invariant every allocation maintains —
     * and a transfer cancellation restores — is
     * allocated_value_paisa = this figure at allocated_milli.
     */
    private static function cumulativeValuePaisa(StockBatch $batch, string $allocatedMilli): int
    {
        if ($batch->quantity_milli <= 0 || $batch->batch_value_paisa < 0
            || bccomp($allocatedMilli, '0') < 0) {
            throw ValidationException::withMessages(['quantity' => 'Inventory batch figures are invalid.']);
        }

        return self::toInt(self::roundHalfUpDiv(
            bcmul($allocatedMilli, (string) $batch->batch_value_paisa),
            (string) $batch->quantity_milli,
        ));
    }

    /**
     * Micro-paisa per canonical unit, round-half-up. Derived
     * display/reference figure only; batch_value_paisa stays
     * authoritative (plan 1.3).
     */
    public static function unitCostMicro(int $quantityMilli, int $valuePaisa): int
    {
        if ($quantityMilli <= 0 || $valuePaisa < 0) {
            throw ValidationException::withMessages(['quantity' => 'Inventory quantity or value is invalid.']);
        }

        // value_paisa x 10^6 micro/paisa / (quantity_milli/1000 units)
        return self::toInt(self::roundHalfUpDiv(
            bcmul((string) $valuePaisa, '1000000000'),
            (string) $quantityMilli,
        ));
    }

    /** Branch timezone: branch column, else tenant, else Asia/Dhaka. */
    public function branchTimezone(Branch $branch): string
    {
        if (! empty($branch->timezone)) {
            if (! in_array($branch->timezone, timezone_identifiers_list(), true)) {
                throw ValidationException::withMessages(['timezone' => 'Branch timezone is not a valid IANA timezone.']);
            }

            return $branch->timezone;
        }
        $tenantTz = Tenant::query()->whereKey($branch->tenant_id)->value('timezone');

        return $tenantTz ?: 'Asia/Dhaka';
    }

    private function batchByIdempotencyKey(int $tenantId, string $key): ?StockBatch
    {
        return StockBatch::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $key)
            ->first();
    }

    private function replayReceipt(StockBatch $existing, string $payloadHash): StockBatch
    {
        if (! hash_equals((string) $existing->payload_hash, $payloadHash)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This receipt key was already used for a different batch.',
            ]);
        }

        return $existing;
    }

    /** round_half_up(numerator / denominator) for non-negative bcmath integers. */
    private static function roundHalfUpDiv(string $numerator, string $denominator): string
    {
        $quotient = bcdiv($numerator, $denominator, 0);
        $remainder = bcmod($numerator, $denominator);
        if (bccomp(bcmul($remainder, '2'), $denominator) >= 0) {
            $quotient = bcadd($quotient, '1');
        }

        return $quotient;
    }

    private static function ceilDiv(string $numerator, string $denominator): string
    {
        $quotient = bcdiv($numerator, $denominator, 0);

        return bccomp(bcmod($numerator, $denominator), '0') > 0
            ? bcadd($quotient, '1')
            : $quotient;
    }

    private static function toInt(string $value): int
    {
        if (bccomp($value, (string) PHP_INT_MAX) > 0 || bccomp($value, (string) PHP_INT_MIN) < 0) {
            throw ValidationException::withMessages(['quantity' => 'Inventory quantity or value is too large to represent exactly.']);
        }

        return (int) $value;
    }
}
