<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\ModifierRecipeEffect;
use App\Modules\Inventory\Models\RecipeVersion;
use App\Modules\Inventory\Models\RecipeVersionLine;
use App\Modules\Inventory\Models\StockAllocation;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockDeduction;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockShortage;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase 3 P3-02a stock engine (docs/PHASE-3-PLAN.md sections
 * 1, 3, 4.1, 4.2): manual/opening batch receipt and the
 * exactly-once FEFO deduction posted atomically with the
 * served transition. No UI, counts, transfers or waste here —
 * those are later P3-02 slices.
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
        if (! $ingredient->is_active) {
            throw ValidationException::withMessages(['ingredient' => 'This ingredient is inactive; reactivate it before receiving stock.']);
        }

        $quantityMilli = (int) $attrs['quantity_milli'];
        $valuePaisa = (int) $attrs['batch_value_paisa'];
        $sourceType = $attrs['source_type'] ?? 'manual';
        if ($quantityMilli <= 0) {
            throw ValidationException::withMessages(['quantity_milli' => 'Batch quantity must be positive.']);
        }
        if ($valuePaisa < 0) {
            throw ValidationException::withMessages(['batch_value_paisa' => 'Batch value cannot be negative.']);
        }
        if (! in_array($sourceType, ['manual', 'opening'], true)) {
            throw ValidationException::withMessages(['source_type' => 'Only manual or opening batches can be recorded here; purchasing receipts arrive in P3-03.']);
        }

        $tz = $this->branchTimezone($branch);
        $expiryDate = $attrs['expiry_date'] ?? null;
        if ($expiryDate !== null && CarbonImmutable::createFromFormat('Y-m-d', $expiryDate)?->format('Y-m-d') !== $expiryDate) {
            throw ValidationException::withMessages(['expiry_date' => 'Expiry date must be a valid Y-m-d date.']);
        }
        $expiresAt = isset($attrs['expires_at']) ? CarbonImmutable::parse($attrs['expires_at']) : null;
        if ($expiresAt !== null && $expiryDate === null) {
            // Normalise so FEFO ordering has one calendar key;
            // exclusion still checks the exact instant.
            $expiryDate = $expiresAt->setTimezone($tz)->toDateString();
        }
        if ($expiryDate !== null && $expiryDate < CarbonImmutable::now($tz)->toDateString()) {
            throw ValidationException::withMessages(['expiry_date' => 'This batch is already expired in the branch timezone.']);
        }
        if ($expiresAt !== null && ! $expiresAt->isFuture()) {
            throw ValidationException::withMessages(['expires_at' => 'This batch is already expired.']);
        }
        $receivedAt = isset($attrs['received_at']) ? CarbonImmutable::parse($attrs['received_at']) : CarbonImmutable::now();

        $payloadHash = hash('sha256', json_encode([
            $branch->id, $ingredient->id, $quantityMilli, $valuePaisa, $sourceType,
            $expiryDate, $expiresAt?->toIso8601String(),
            // received_at only when caller-supplied: a retry that
            // omits it must still match the original payload.
            $attrs['received_at'] ?? null,
        ], JSON_THROW_ON_ERROR));

        $existing = $this->batchByIdempotencyKey($branch->tenant_id, $attrs['idempotency_key']);
        if ($existing !== null) {
            return $this->replayReceipt($existing, $payloadHash);
        }

        try {
            return DB::transaction(function () use ($actor, $branch, $ingredient, $quantityMilli, $valuePaisa, $sourceType, $expiryDate, $expiresAt, $receivedAt, $attrs, $payloadHash) {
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
                    'reason' => $attrs['reason'] ?? $sourceType,
                    'created_at' => now(),
                ]);

                return $batch;
            });
        } catch (QueryException $e) {
            // Concurrent same-key receipt won the unique index.
            $winner = $this->batchByIdempotencyKey($branch->tenant_id, $attrs['idempotency_key']);
            if ($winner !== null) {
                return $this->replayReceipt($winner, $payloadHash);
            }
            throw $e;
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
     */
    public function postDeductionForServe(Order $order, OrderItem $item): StockDeduction
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('postDeductionForServe must run inside the fulfilment transaction with the order item locked.');
        }
        $existing = StockDeduction::withoutTenantScope()
            ->where('order_item_id', $item->id)
            ->lockForUpdate()
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $branch = Branch::withoutTenantScope()->findOrFail($order->branch_id);
        $actor = app(TenantContext::class)->membership();
        $actorId = $actor !== null && $actor->tenant_id === $order->tenant_id ? $actor->id : null;

        $deduction = StockDeduction::create([
            'tenant_id' => $order->tenant_id,
            'branch_id' => $order->branch_id,
            'order_item_id' => $item->id,
            'recipe_version_id' => $item->recipe_version_id,
            'status' => $item->recipe_version_id === null ? 'no_recipe' : 'pending',
            'total_cost_paisa' => 0,
            'idempotency_key' => 'serve:order-item:'.$item->id,
            'payload_hash' => hash('sha256', json_encode([
                $item->id, $item->recipe_version_id, $item->qty,
                $item->modifiers()->orderBy('modifier_id')->pluck('modifier_id')->all(),
            ], JSON_THROW_ON_ERROR)),
            'actor_membership_id' => $actorId,
            'posted_at' => now(),
        ]);

        if ($item->recipe_version_id === null) {
            // Missing recipe (plan 2.2): sellable, cost unknown,
            // never silently zero-costed with allocations.
            return $deduction;
        }

        $required = $this->requiredQuantities($item);
        $tz = $this->branchTimezone($branch);
        $branchToday = CarbonImmutable::now($tz)->toDateString();
        $now = CarbonImmutable::now();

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
                // Expiry re-checked inside the transaction (plan
                // 4.2): expiry_date is allocatable through the end
                // of that branch-local date; expires_at while the
                // current instant is before it. Independent of
                // the business-day cutoff.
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

        $shortages = [];
        foreach ($required as $ingredientId => $quantityMilli) {
            $available = (int) $candidates[$ingredientId]->sum('remaining_milli');
            if ($available < $quantityMilli) {
                $shortages[$ingredientId] = $quantityMilli - $available;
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

        $totalCost = 0;
        foreach ($required as $ingredientId => $quantityMilli) {
            $uncovered = $quantityMilli;
            foreach ($candidates[$ingredientId] as $batch) {
                if ($uncovered === 0) {
                    break;
                }
                $take = min($uncovered, $batch->remaining_milli);
                $cost = self::cumulativeAllocationCost($batch, $take);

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
                    'cost_paisa' => -$cost,
                    'reference_type' => 'order_item',
                    'reference_id' => $item->id,
                    'actor_membership_id' => $actorId,
                    'business_date' => BusinessDate::forBranch($branch),
                    'created_at' => now(),
                ]);

                $batch->forceFill([
                    'remaining_milli' => $batch->remaining_milli - $take,
                    'allocated_milli' => $batch->allocated_milli + $take,
                    'allocated_value_paisa' => $batch->allocated_value_paisa + $cost,
                    'status' => $batch->remaining_milli - $take === 0 ? 'depleted' : 'active',
                    'version' => $batch->version + 1,
                ])->save();

                $totalCost += $cost;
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
            'total_cost_paisa' => $totalCost,
        ])->save();

        return $deduction;
    }

    /**
     * Required milli-units per ingredient for this order item:
     * recipe lines (wastage-adjusted, rounded up to the milli)
     * plus versioned modifier effects for the modifiers actually
     * selected, all scaled by item quantity. Remove effects
     * clamp at zero per ingredient. Optional lines deduct like
     * any other line until order lines carry an optional-item
     * selection (theoretical cost sums all lines, plan 2.2).
     *
     * @return array<int, int> ingredient_id => quantity_milli (>0), id order
     */
    private function requiredQuantities(OrderItem $item): array
    {
        $version = RecipeVersion::withoutTenantScope()->findOrFail($item->recipe_version_id);
        $required = [];

        $lines = RecipeVersionLine::withoutTenantScope()
            ->where('recipe_version_id', $version->id)
            ->orderBy('ingredient_id')
            ->get();
        foreach ($lines as $line) {
            // ceil(base * (10000 + bp) / 10000) in bcmath: base
            // can be large and floats are banned (plan 1.2).
            $base = bcmul((string) $line->quantity_milli, (string) $item->qty);
            $adjusted = self::ceilDiv(
                bcmul($base, (string) (10000 + $line->wastage_bp)),
                '10000',
            );
            $required[$line->ingredient_id] = ($required[$line->ingredient_id] ?? 0) + self::toInt($adjusted);
        }

        $modifierIds = $item->modifiers()->pluck('modifier_id')->all();
        if ($modifierIds !== []) {
            $effects = ModifierRecipeEffect::withoutTenantScope()
                ->where('recipe_version_id', $version->id)
                ->whereIn('modifier_id', $modifierIds)
                ->orderBy('ingredient_id')
                ->get();
            foreach ($effects as $effect) {
                $delta = $effect->quantity_milli * $item->qty;
                $current = $required[$effect->ingredient_id] ?? 0;
                $required[$effect->ingredient_id] = $effect->effect_type === 'add'
                    ? $current + $delta
                    : max(0, $current - $delta);
            }
        }

        $required = array_filter($required, fn (int $qty) => $qty > 0);
        ksort($required);

        return $required;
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
        $cumulativeMilli = bcadd((string) $batch->allocated_milli, (string) $takeMilli);
        $cumulativeValue = self::roundHalfUpDiv(
            bcmul($cumulativeMilli, (string) $batch->batch_value_paisa),
            (string) $batch->quantity_milli,
        );

        return self::toInt(bcsub($cumulativeValue, (string) $batch->allocated_value_paisa));
    }

    /**
     * Micro-paisa per canonical unit, round-half-up. Derived
     * display/reference figure only; batch_value_paisa stays
     * authoritative (plan 1.3).
     */
    public static function unitCostMicro(int $quantityMilli, int $valuePaisa): int
    {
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
