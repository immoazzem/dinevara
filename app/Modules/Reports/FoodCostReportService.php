<?php

namespace App\Modules\Reports;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Refund;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Inventory\Models\CostSnapshot;
use App\Modules\Inventory\Models\FoodCostPeriodClose;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\ModifierRecipeEffect;
use App\Modules\Inventory\Models\RecipeVersionLine;
use App\Modules\Inventory\Models\StockDeduction;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockShortage;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Purchasing\Models\PurchasePriceHistory;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Food-cost acceptance milestone (Phase 3 plan section 6).
 *
 * One branch, one business-date range. The report is built
 * from issued financial records and the append-only stock
 * ledger only — never from mutable batch caches — so the
 * physical reconciliation identity holds by classification:
 *
 *   opening + purchases + other receipts − supplier returns
 *   − actual cost − transfers out + transfers in
 *   ± approved count adjustments = closing
 *
 * Classification rules that keep the identity exact:
 *  - actual cost = deduction + shortage-resolution + waste
 *    + spoilage (expiry write-offs are spoilage, counted
 *    once) + valuation adjustments. A consumed supplier
 *    return's variance is a negative valuation expense and
 *    the return line carries the full credit, so the pair
 *    nets to the physical stock that left. A transfer-cancel
 *    rounding adjustment is consumption expense, never
 *    transfer income/loss.
 *  - count adjustments are their own reconciling line,
 *    never consumption cost.
 *  - unresolved shortages are a management estimate at
 *    reference cost, reported separately from physical
 *    actual cost (plan 4.0).
 *  - unknown-cost movements (null cost) make the affected
 *    totals incomplete (null), never known zero; missing
 *    recipes and missing reference costs do the same for
 *    theoretical cost. Percentages are not presented
 *    against zero/negative net food sales or incomplete
 *    actual cost, and the actual percentage is also
 *    suppressed when a served item has no deduction (or no
 *    recipe): ledger actual cost then understates the
 *    consumption behind the sales in the denominator.
 *  - a refunded item's deduction cost is allocated across
 *    every live invoice covering the item (even-split
 *    shares each carry the item), cumulatively per item
 *    over all refunds, so refunding every share — or one
 *    invoice in partial refunds across periods — allocates
 *    the deduction exactly once, odd paisa included.
 *  - a period is closed only by its period-close marker,
 *    captured atomically with the snapshot set in one
 *    serializable transaction, so a late correction
 *    committing mid-close cannot tear the capture;
 *    snapshot rows without a marker are a partial capture
 *    and flag the report incomplete instead of posing as
 *    a close.
 *
 * Reference cost is the weighted-average closing-stock cost
 * at period end (price-history as-of fallback when closing
 * stock is zero), or the immutable cost snapshot when the
 * period has been closed.
 *
 * Net food sales use each invoice's VAT policy snapshot:
 * exclusive VAT was never in the food subtotal, while
 * inclusive VAT is allocated between discounted food and
 * service charge and the food share is excluded, so split
 * shares and mixed-policy invoices each reconcile to their
 * own issued total. A period can close only after its last
 * business date has ended and coverage is complete;
 * otherwise closing would freeze a null or soon-stale
 * reference cost as historical evidence.
 */
class FoodCostReportService
{
    /** Movement types whose cost is recorded consumption. */
    private const ACTUAL_TYPES = ['deduction', 'shortage_resolution', 'waste', 'spoilage', 'valuation_adjustment'];

    /**
     * @return array<string, mixed>
     */
    public function report(TenantMembership $actor, Branch $branch, string $from, string $to): array
    {
        $this->authorize($actor, $branch);
        [$from, $to] = $this->validateRange($from, $to);

        return $this->consistentRead(fn () => $this->buildReport($branch, $from, $to));
    }

    /**
     * Close a period: snapshot every tenant ingredient's
     * reference cost for this branch/period. Idempotent —
     * a second close returns the existing snapshots, and
     * concurrent closes produce exactly one set (branch row
     * lock plus the period unique index).
     *
     * The capture runs in one serializable transaction on
     * PostgreSQL: the coverage report, movement rows,
     * ingredient set and reference costs all read one
     * snapshot, so a late correction (price history,
     * movement, invoice, refund) committing mid-close is
     * either wholly inside the capture or wholly after it —
     * never torn across the marker and the snapshot set.
     * Serialization failures retry the whole capture a
     * bounded number of times; a concurrent close that won
     * in the meantime returns its set instead.
     *
     * @return EloquentCollection<int, CostSnapshot>
     */
    public function closePeriod(TenantMembership $actor, Branch $branch, string $from, string $to): EloquentCollection
    {
        $this->authorize($actor, $branch);
        if (! in_array($actor->role, ['owner', 'manager'], true)) {
            // Accountant access is read-only (plan 10.4);
            // closing writes historical evidence.
            throw new AuthorizationException('Closing a food-cost period requires an owner or manager.');
        }
        [$from, $to] = $this->validateRange($from, $to);

        // Only a transaction this call owns can be raised to
        // serializable (and retried); inside a caller's
        // transaction the capture reads that transaction's
        // snapshot, exactly like the report read.
        $ownsTransaction = DB::transactionLevel() === 0;
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                return DB::transaction(function () use ($actor, $branch, $from, $to, $ownsTransaction) {
                    if ($ownsTransaction && DB::connection()->getDriverName() === 'pgsql') {
                        // Before the first query: every read
                        // below then shares one snapshot.
                        DB::statement('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
                    }
                    Branch::withoutTenantScope()->whereKey($branch->id)->lockForUpdate()->firstOrFail();

                    if ($this->periodClose($branch, $from, $to) !== null) {
                        return $this->snapshots($branch, $from, $to);
                    }
                    if ($this->snapshots($branch, $from, $to)->isNotEmpty()) {
                        // Snapshot rows with no close marker are a
                        // partial capture. Completing the set now
                        // would mix capture instants, and blessing
                        // it would freeze missing references.
                        throw ValidationException::withMessages([
                            'period' => 'A food-cost period cannot close over a partial cost-snapshot capture with no period-close marker.',
                        ]);
                    }

                    if ($to >= BusinessDate::forBranch($branch)) {
                        throw ValidationException::withMessages([
                            'period' => 'A food-cost period cannot close before its last business date has ended.',
                        ]);
                    }
                    $report = $this->buildReport($branch, $from, $to);
                    $incompleteClosing = collect($report['ingredients'])->contains(
                        fn (array $row) => $row['closing_quantity_milli'] !== 0
                            && ($row['reference_cost_micro'] === null || $row['closing_value_paisa'] === null),
                    );
                    if (! $report['coverage']['complete'] || $incompleteClosing
                        || $report['reconciliation']['identity_holds'] === false) {
                        $reasons = $report['coverage']['incomplete_reasons'];
                        if ($incompleteClosing) {
                            $reasons[] = 'incomplete_closing_cost';
                        }
                        if ($report['reconciliation']['identity_holds'] === false) {
                            $reasons[] = 'reconciliation_mismatch';
                        }
                        throw ValidationException::withMessages([
                            'period' => 'A food-cost period cannot close with incomplete cost coverage: '
                                .implode(', ', array_unique($reasons)).'.',
                        ]);
                    }

                    $rows = $this->movementRows($branch, $from, $to);
                    $ingredients = Ingredient::withoutTenantScope()
                        ->where('tenant_id', $branch->tenant_id)
                        ->orderBy('id')
                        ->get();

                    // Capture the marker and the snapshot set in
                    // this one transaction: the marker is what
                    // makes the period closed, including when the
                    // ingredient set (and snapshot set) is empty.
                    $computedAt = now();
                    FoodCostPeriodClose::create([
                        'tenant_id' => $branch->tenant_id,
                        'branch_id' => $branch->id,
                        'period_start' => $from,
                        'period_end' => $to,
                        'closed_by_membership_id' => $actor->id,
                        'computed_at' => $computedAt,
                    ]);

                    $created = new EloquentCollection;
                    foreach ($ingredients as $ingredient) {
                        $row = $rows[$ingredient->id] ?? $this->emptyRow($ingredient->id);
                        $created->push(CostSnapshot::create([
                            'tenant_id' => $branch->tenant_id,
                            'branch_id' => $branch->id,
                            'ingredient_id' => $ingredient->id,
                            'period_start' => $from,
                            'period_end' => $to,
                            'reference_cost_micro' => $this->liveReferenceCostMicro($branch, $to, $row),
                            'closing_quantity_milli' => $this->toInt($row['closing_quantity_milli']),
                            'closing_value_paisa' => $row['unknown_movements'] > 0
                                ? null
                                : $this->toInt($row['closing_value_paisa']),
                            'closed_by_membership_id' => $actor->id,
                            'computed_at' => $computedAt,
                        ]));
                    }

                    return $created;
                });
            } catch (QueryException $e) {
                if (! $ownsTransaction) {
                    throw $e;
                }
                // A concurrent close committed first and this
                // transaction hit a period unique index (or a
                // serialization conflict against it): the
                // period is closed, return the winning set.
                if ($this->periodClose($branch, $from, $to) !== null) {
                    return $this->snapshots($branch, $from, $to);
                }
                // Serializable capture lost to a concurrent
                // late correction: recapture from a fresh
                // snapshot, bounded so continuous writes fail
                // loudly instead of spinning.
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                if ($attempt < 5 && in_array($sqlState, ['40001', '40P01'], true)) {
                    continue;
                }
                throw $e;
            }
        }
    }

    /** @return array<string, mixed> */
    private function buildReport(Branch $branch, string $from, string $to): array
    {
        $rows = $this->movementRows($branch, $from, $to);
        $periodClose = $this->periodClose($branch, $from, $to);
        $snapshots = $this->snapshots($branch, $from, $to)->keyBy('ingredient_id');
        $partialCapture = $periodClose === null && $snapshots->isNotEmpty();
        $theoretical = $this->theoreticalQuantities($branch, $from, $to);
        $shortages = $this->unresolvedShortages($branch, $to);

        // Ingredient universe: anything with movements, a
        // theoretical requirement, an unresolved shortage or
        // a snapshot. A required ingredient with no stock
        // history must still appear (missing reference).
        $ingredientIds = array_unique(array_merge(
            array_keys($rows),
            array_keys($theoretical['quantities']),
            array_keys($shortages),
            $snapshots->keys()->all(),
        ));
        sort($ingredientIds);
        $ingredients = Ingredient::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->whereIn('id', $ingredientIds)
            ->get()
            ->keyBy('id');

        $missingReference = [];
        $theoreticalNumerator = '0'; // paisa x 10^13, exact
        $theoreticalKnown = $theoretical['no_recipe_item_count'] === 0
            && $theoretical['served_without_deduction_count'] === 0;
        $priceVarianceNumerator = '0';
        $priceVarianceKnown = true;
        $shortageEstimateNumerator = '0';
        $shortageEstimateKnown = true;

        foreach ($ingredientIds as $ingredientId) {
            $row = $rows[$ingredientId] ?? $this->emptyRow($ingredientId);
            $ingredient = $ingredients->get($ingredientId);
            $row['name_en'] = $ingredient?->name_en;
            $row['canonical_unit'] = $ingredient?->canonical_unit;

            $snapshot = $snapshots->get($ingredientId);
            if ($periodClose !== null) {
                // Closed period: only snapshot references are
                // authoritative. An ingredient created after
                // the close has none — incomplete, not live.
                $reference = $snapshot?->reference_cost_micro;
            } else {
                $reference = $this->liveReferenceCostMicro($branch, $to, $row);
            }
            $row['reference_cost_micro'] = $reference;

            $requiredNumerator = $theoretical['quantities'][$ingredientId] ?? '0';
            $row['theoretical_quantity_milli'] = $this->decimalMilli($requiredNumerator);
            if (bccomp($requiredNumerator, '0') > 0) {
                if ($reference === null) {
                    $missingReference[] = $ingredientId;
                    $theoreticalKnown = false;
                    $row['theoretical_cost_paisa'] = null;
                } else {
                    $costNumerator = bcmul($requiredNumerator, (string) $reference);
                    $theoreticalNumerator = bcadd($theoreticalNumerator, $costNumerator);
                    $row['theoretical_cost_paisa'] = $this->roundHalfUpDivInt($costNumerator, '10000000000000');
                }
            } else {
                $row['theoretical_cost_paisa'] = 0;
            }

            // Price variance: actual served quantity valued at
            // reference vs what the batches actually cost.
            if (bccomp($row['served_quantity_milli'], '0') > 0 || bccomp($row['deduction_cost_paisa'], '0') !== 0) {
                if ($reference === null || $row['unknown_actual_movements'] > 0) {
                    $priceVarianceKnown = false;
                    if ($reference === null && ! in_array($ingredientId, $missingReference, true)) {
                        $missingReference[] = $ingredientId;
                    }
                } else {
                    $atReference = bcmul(
                        bcmul($row['served_quantity_milli'], '10000'),
                        (string) $reference,
                    );
                    $actualNumerator = bcmul($row['served_cost_paisa'], '10000000000000');
                    $priceVarianceNumerator = bcadd(
                        $priceVarianceNumerator,
                        bcsub($actualNumerator, $atReference),
                    );
                }
            }

            $shortageQty = $shortages[$ingredientId] ?? '0';
            $row['unresolved_shortage_quantity_milli'] = $this->toInt($shortageQty);
            if (bccomp($shortageQty, '0') > 0) {
                if ($reference === null) {
                    $shortageEstimateKnown = false;
                    if (! in_array($ingredientId, $missingReference, true)) {
                        $missingReference[] = $ingredientId;
                    }
                } else {
                    $shortageEstimateNumerator = bcadd(
                        $shortageEstimateNumerator,
                        bcmul(bcmul($shortageQty, '10000'), (string) $reference),
                    );
                }
            }

            $rows[$ingredientId] = $this->presentRow($row);
        }
        ksort($rows);

        $totals = $this->totals($rows);
        $sales = $this->sales($branch, $from, $to, $theoretical['no_recipe_item_ids']);

        $actualKnown = $totals['unknown_actual_movements'] === 0;
        $actualCost = $actualKnown ? $totals['known_actual_cost_paisa'] : null;
        $theoreticalCost = $theoreticalKnown
            ? $this->roundHalfUpDivInt($theoreticalNumerator, '10000000000000')
            : null;
        $variance = $actualCost !== null && $theoreticalCost !== null
            ? $actualCost - $theoreticalCost
            : null;
        $priceVariance = $variance !== null && $priceVarianceKnown
            ? $this->roundHalfUpDivInt($priceVarianceNumerator, '10000000000000')
            : null;
        // Usage is the exact residual so price + usage always
        // reconciles to the paisa (waste, spoilage, quantity
        // differences and rounding live here).
        $usageVariance = $variance !== null && $priceVariance !== null
            ? $variance - $priceVariance
            : null;
        $shortageEstimate = $shortageEstimateKnown
            ? $this->roundHalfUpDivInt($shortageEstimateNumerator, '10000000000000')
            : null;

        $netSales = $sales['net_food_sales_paisa'];
        $percentageStatus = match (true) {
            $netSales === 0 => 'n/a — no net food sales',
            $netSales < 0 => 'n/a — net refunds exceed sales',
            default => 'ok',
        };
        $actualPercentage = $netSales > 0 && $actualCost !== null
            && $theoretical['no_recipe_item_count'] === 0
            && $theoretical['served_without_deduction_count'] === 0
            ? $this->percent($actualCost, $netSales)
            : null;
        $theoreticalPercentage = $netSales > 0 && $theoreticalCost !== null
            ? $this->percent($theoreticalCost, $netSales)
            : null;

        $incompleteReasons = [];
        if ($theoretical['no_recipe_item_count'] > 0) {
            $incompleteReasons[] = 'no_recipe';
        }
        if ($theoretical['served_without_deduction_count'] > 0) {
            $incompleteReasons[] = 'served_without_deduction';
        }
        if ($missingReference !== []) {
            $incompleteReasons[] = 'missing_reference_cost';
        }
        if ($totals['unknown_movements'] > 0) {
            $incompleteReasons[] = 'unknown_cost_movements';
        }
        if ($partialCapture) {
            $incompleteReasons[] = 'incomplete_period_close';
        }

        $inTransit = $this->inTransit($branch, $to);
        $identityHolds = null;
        if ($totals['unknown_movements'] === 0 && $actualCost !== null) {
            $computed = $totals['opening_value_paisa']
                + $totals['purchases_value_paisa']
                + $totals['other_receipts_value_paisa']
                - $totals['supplier_returns_value_paisa']
                - $actualCost
                - $totals['transfers_out_value_paisa']
                + $totals['transfers_in_value_paisa']
                + $totals['count_adjustments_value_paisa'];
            $identityHolds = $computed === $totals['closing_value_paisa'];
        }

        return [
            'branch_id' => $branch->id,
            'period_start' => $from,
            'period_end' => $to,
            'sales' => $sales,
            'costs' => [
                'theoretical_cost_paisa' => $theoreticalCost,
                'known_theoretical_cost_paisa' => $this->roundHalfUpDivInt($theoreticalNumerator, '10000000000000'),
                'deduction_cost_paisa' => $totals['deduction_cost_paisa'],
                'shortage_resolution_cost_paisa' => $totals['shortage_resolution_cost_paisa'],
                'waste_cost_paisa' => $totals['waste_cost_paisa'],
                'spoilage_cost_paisa' => $totals['spoilage_cost_paisa'],
                'expiry_spoilage_cost_paisa' => $totals['expiry_spoilage_cost_paisa'],
                'valuation_adjustment_expense_paisa' => $totals['valuation_adjustment_expense_paisa'],
                'known_actual_cost_paisa' => $totals['known_actual_cost_paisa'],
                'actual_cost_paisa' => $actualCost,
                'variance_paisa' => $variance,
                'price_variance_paisa' => $priceVariance,
                'usage_variance_paisa' => $usageVariance,
                'management_actual_cost_paisa' => $actualCost !== null && $shortageEstimate !== null
                    ? $actualCost + $shortageEstimate
                    : null,
            ],
            'percentages' => [
                'actual' => $actualPercentage,
                'theoretical' => $theoreticalPercentage,
                'status' => $percentageStatus,
            ],
            'shortages' => [
                'unresolved_quantity_milli' => $totals['unresolved_shortage_quantity_milli'],
                'estimate_paisa' => $shortageEstimate,
            ],
            'reconciliation' => [
                'opening_value_paisa' => $totals['unknown_opening_movements'] > 0 ? null : $totals['opening_value_paisa'],
                'purchases_value_paisa' => $totals['purchases_value_paisa'],
                'other_receipts_value_paisa' => $totals['other_receipts_value_paisa'],
                'supplier_returns_value_paisa' => $totals['supplier_returns_value_paisa'],
                'actual_cost_paisa' => $actualCost,
                'transfers_out_value_paisa' => $totals['transfers_out_value_paisa'],
                'transfers_in_value_paisa' => $totals['transfers_in_value_paisa'],
                'count_adjustments_value_paisa' => $totals['count_adjustments_value_paisa'],
                'closing_value_paisa' => $totals['unknown_movements'] > 0 ? null : $totals['closing_value_paisa'],
                'in_transit_quantity_milli' => $inTransit['quantity_milli'],
                'in_transit_value_paisa' => $inTransit['value_paisa'],
                'identity_holds' => $identityHolds,
            ],
            'coverage' => [
                'complete' => $incompleteReasons === [],
                'incomplete_reasons' => $incompleteReasons,
                'missing_reference_ingredient_ids' => $missingReference,
                'no_recipe_item_count' => $theoretical['no_recipe_item_count'],
                'served_without_deduction_count' => $theoretical['served_without_deduction_count'],
                'unknown_cost_movement_count' => $totals['unknown_movements'],
            ],
            'snapshot' => [
                'used' => $periodClose !== null,
                'computed_at' => $periodClose?->computed_at?->toIso8601String(),
            ],
            'ingredients' => $rows,
        ];
    }

    /**
     * Per-ingredient ledger aggregation up to period end.
     * Values are bcmath strings until presentation.
     *
     * @return array<int, array<string, mixed>>
     */
    private function movementRows(Branch $branch, string $from, string $to): array
    {
        $movements = StockMovement::withoutTenantScope()
            ->where('stock_movements.tenant_id', $branch->tenant_id)
            ->where('stock_movements.branch_id', $branch->id)
            ->where('stock_movements.business_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->leftJoin('stock_batches', 'stock_batches.id', '=', 'stock_movements.batch_id')
            ->orderBy('stock_movements.business_date')
            ->orderBy('stock_movements.id')
            ->get([
                'stock_movements.*',
                'stock_batches.source_type as batch_source_type',
            ]);

        $rows = [];
        foreach ($movements as $movement) {
            $ingredientId = (int) $movement->ingredient_id;
            $rows[$ingredientId] ??= $this->emptyRow($ingredientId);
            $row = &$rows[$ingredientId];
            $quantity = (string) $movement->quantity_milli;
            $cost = $movement->cost_paisa === null ? null : (string) $movement->cost_paisa;
            $inPeriod = substr((string) $movement->business_date, 0, 10) >= $from;

            if ($movement->type === 'shortage') {
                // Management demand estimate, never physical
                // stock or value (plan 4.0).
                if ($inPeriod) {
                    $row['shortage_quantity_milli'] = bcadd(
                        $row['shortage_quantity_milli'],
                        bcsub('0', $quantity),
                    );
                }
                unset($row);

                continue;
            }

            if ($cost === null) {
                $row['unknown_movements']++;
                if (! $inPeriod) {
                    $row['unknown_opening_movements']++;
                }
                if ($inPeriod && in_array($movement->type, self::ACTUAL_TYPES, true)) {
                    $row['unknown_actual_movements']++;
                }
            }
            $knownCost = $cost ?? '0';

            $row['closing_quantity_milli'] = bcadd($row['closing_quantity_milli'], $quantity);
            // A consumed supplier return's variance movement
            // is a cost offset, not stock value: the physical
            // stock already left through consumption/return.
            // Transfer-cancel rounding, by contrast, restores
            // batch valuation and does move closing value.
            $stockValueCost = $movement->type === 'valuation_adjustment'
                && $movement->reason === 'supplier_return_consumed'
                ? '0'
                : $knownCost;
            $row['closing_value_paisa'] = bcadd($row['closing_value_paisa'], $stockValueCost);

            if (! $inPeriod) {
                $row['opening_quantity_milli'] = bcadd($row['opening_quantity_milli'], $quantity);
                $row['opening_value_paisa'] = bcadd($row['opening_value_paisa'], $stockValueCost);
                unset($row);

                continue;
            }

            switch ($movement->type) {
                case 'receipt':
                    if ($movement->getAttribute('batch_source_type') === 'purchase') {
                        $row['purchases_quantity_milli'] = bcadd($row['purchases_quantity_milli'], $quantity);
                        $row['purchases_value_paisa'] = bcadd($row['purchases_value_paisa'], $knownCost);
                    } else {
                        $row['other_receipts_quantity_milli'] = bcadd($row['other_receipts_quantity_milli'], $quantity);
                        $row['other_receipts_value_paisa'] = bcadd($row['other_receipts_value_paisa'], $knownCost);
                    }
                    break;
                case 'return':
                    $row['supplier_returns_value_paisa'] = bcsub($row['supplier_returns_value_paisa'], $knownCost);
                    break;
                case 'deduction':
                case 'shortage_resolution':
                    $key = $movement->type === 'deduction' ? 'deduction_cost_paisa' : 'shortage_resolution_cost_paisa';
                    $row[$key] = bcsub($row[$key], $knownCost);
                    $row['served_quantity_milli'] = bcsub($row['served_quantity_milli'], $quantity);
                    $row['served_cost_paisa'] = bcsub($row['served_cost_paisa'], $knownCost);
                    break;
                case 'waste':
                    $row['waste_cost_paisa'] = bcsub($row['waste_cost_paisa'], $knownCost);
                    break;
                case 'spoilage':
                    $row['spoilage_cost_paisa'] = bcsub($row['spoilage_cost_paisa'], $knownCost);
                    if ($movement->reason === 'expiry') {
                        $row['expiry_spoilage_cost_paisa'] = bcsub($row['expiry_spoilage_cost_paisa'], $knownCost);
                    }
                    break;
                case 'valuation_adjustment':
                    // Consumed-return variance carries a
                    // negative movement cost and reduces
                    // expense by that amount; transfer-cancel
                    // rounding is the opposite sign (its
                    // movement restores stock value).
                    $row['valuation_adjustment_expense_paisa'] = $movement->reason === 'supplier_return_consumed'
                        ? bcadd($row['valuation_adjustment_expense_paisa'], $knownCost)
                        : bcsub($row['valuation_adjustment_expense_paisa'], $knownCost);
                    if ($movement->reason === 'supplier_return_consumed') {
                        // The return line carries the full
                        // credit; the negative expense above
                        // keeps actual cost physical.
                        $row['supplier_returns_value_paisa'] = bcsub($row['supplier_returns_value_paisa'], $knownCost);
                    }
                    break;
                case 'transfer_out':
                    $row['transfers_out_quantity_milli'] = bcsub($row['transfers_out_quantity_milli'], $quantity);
                    $row['transfers_out_value_paisa'] = bcsub($row['transfers_out_value_paisa'], $knownCost);
                    break;
                case 'transfer_in':
                    $row['transfers_in_quantity_milli'] = bcadd($row['transfers_in_quantity_milli'], $quantity);
                    $row['transfers_in_value_paisa'] = bcadd($row['transfers_in_value_paisa'], $knownCost);
                    break;
                case 'count_variance':
                    $row['count_adjustment_quantity_milli'] = bcadd($row['count_adjustment_quantity_milli'], $quantity);
                    $row['count_adjustment_value_paisa'] = bcadd($row['count_adjustment_value_paisa'], $knownCost);
                    break;
                default:
                    // Unknown future movement type: it still
                    // moved closing stock above, so flag the
                    // report incomplete rather than guessing
                    // its classification.
                    $row['unknown_movements']++;
                    break;
            }
            unset($row);
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function emptyRow(int $ingredientId): array
    {
        return [
            'ingredient_id' => $ingredientId,
            'name_en' => null,
            'canonical_unit' => null,
            'opening_quantity_milli' => '0',
            'opening_value_paisa' => '0',
            'purchases_quantity_milli' => '0',
            'purchases_value_paisa' => '0',
            'other_receipts_quantity_milli' => '0',
            'other_receipts_value_paisa' => '0',
            'supplier_returns_value_paisa' => '0',
            'deduction_cost_paisa' => '0',
            'shortage_resolution_cost_paisa' => '0',
            'waste_cost_paisa' => '0',
            'spoilage_cost_paisa' => '0',
            'expiry_spoilage_cost_paisa' => '0',
            'valuation_adjustment_expense_paisa' => '0',
            'served_quantity_milli' => '0',
            'served_cost_paisa' => '0',
            'shortage_quantity_milli' => '0',
            'transfers_out_quantity_milli' => '0',
            'transfers_out_value_paisa' => '0',
            'transfers_in_quantity_milli' => '0',
            'transfers_in_value_paisa' => '0',
            'count_adjustment_quantity_milli' => '0',
            'count_adjustment_value_paisa' => '0',
            'closing_quantity_milli' => '0',
            'closing_value_paisa' => '0',
            'unknown_movements' => 0,
            'unknown_opening_movements' => 0,
            'unknown_actual_movements' => 0,
            'reference_cost_micro' => null,
            'theoretical_quantity_milli' => '0',
            'theoretical_cost_paisa' => 0,
            'unresolved_shortage_quantity_milli' => 0,
        ];
    }

    /**
     * Convert a bcmath row to presentation ints; actual and
     * closing values become null when unknown-cost movements
     * contaminate them.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentRow(array $row): array
    {
        $knownActual = bcadd(
            bcadd($row['deduction_cost_paisa'], $row['shortage_resolution_cost_paisa']),
            bcadd(
                bcadd($row['waste_cost_paisa'], $row['spoilage_cost_paisa']),
                $row['valuation_adjustment_expense_paisa'],
            ),
        );

        $intKeys = [
            'opening_quantity_milli', 'purchases_quantity_milli', 'purchases_value_paisa',
            'other_receipts_quantity_milli', 'other_receipts_value_paisa',
            'supplier_returns_value_paisa', 'deduction_cost_paisa',
            'shortage_resolution_cost_paisa', 'waste_cost_paisa', 'spoilage_cost_paisa',
            'expiry_spoilage_cost_paisa', 'valuation_adjustment_expense_paisa',
            'served_quantity_milli', 'served_cost_paisa', 'shortage_quantity_milli',
            'transfers_out_quantity_milli', 'transfers_out_value_paisa',
            'transfers_in_quantity_milli', 'transfers_in_value_paisa',
            'count_adjustment_quantity_milli', 'count_adjustment_value_paisa',
            'closing_quantity_milli',
        ];
        foreach ($intKeys as $key) {
            $row[$key] = $this->toInt($row[$key]);
        }
        $row['known_opening_value_paisa'] = $this->toInt($row['opening_value_paisa']);
        $row['opening_value_paisa'] = $row['unknown_opening_movements'] > 0
            ? null
            : $row['known_opening_value_paisa'];
        $row['known_actual_cost_paisa'] = $this->toInt($knownActual);
        $row['actual_cost_paisa'] = $row['unknown_actual_movements'] > 0
            ? null
            : $this->toInt($knownActual);
        // Keep the known closing value for identity checks in
        // totals even when presentation is null.
        $row['known_closing_value_paisa'] = $this->toInt($row['closing_value_paisa']);
        $row['closing_value_paisa'] = $row['unknown_movements'] > 0
            ? null
            : $row['known_closing_value_paisa'];

        return $row;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function totals(array $rows): array
    {
        $keys = [
            'purchases_value_paisa', 'other_receipts_value_paisa', 'supplier_returns_value_paisa',
            'deduction_cost_paisa', 'shortage_resolution_cost_paisa', 'waste_cost_paisa',
            'spoilage_cost_paisa', 'expiry_spoilage_cost_paisa',
            'valuation_adjustment_expense_paisa', 'known_actual_cost_paisa',
            'transfers_out_value_paisa', 'transfers_in_value_paisa',
            'count_adjustment_value_paisa', 'unresolved_shortage_quantity_milli',
            'unknown_movements', 'unknown_opening_movements', 'unknown_actual_movements',
        ];
        $totals = array_fill_keys($keys, 0);
        $totals['opening_value_paisa'] = 0;
        $totals['closing_value_paisa'] = 0;
        foreach ($rows as $row) {
            foreach ($keys as $key) {
                $totals[$key] = $this->toInt(bcadd((string) $totals[$key], (string) $row[$key]));
            }
            // Opening/closing presentation may be null; totals
            // use the known sums and are nulled by the caller
            // when unknown movements exist.
            $totals['closing_value_paisa'] = $this->toInt(bcadd(
                (string) $totals['closing_value_paisa'],
                (string) $row['known_closing_value_paisa'],
            ));
            $totals['opening_value_paisa'] = $this->toInt(bcadd(
                (string) $totals['opening_value_paisa'],
                (string) $row['known_opening_value_paisa'],
            ));
        }
        $totals['count_adjustments_value_paisa'] = $totals['count_adjustment_value_paisa'];

        return $totals;
    }

    /**
     * Exact theoretical quantities per ingredient for items
     * served in the period: numerator over 10,000 milli-units
     * (wastage basis points stay exact; rounding happens
     * once, after aggregation — Fixture C).
     *
     * @return array{quantities: array<int, string>, no_recipe_item_count: int, no_recipe_item_ids: list<int>, served_without_deduction_count: int}
     */
    private function theoreticalQuantities(Branch $branch, string $from, string $to): array
    {
        $deductions = StockDeduction::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->whereNotNull('posted_at')
            ->where('posted_at', '>=', $this->periodStartInstant($branch, $from))
            ->where('posted_at', '<', $this->periodEndInstant($branch, $to))
            ->with('orderItem.modifiers')
            ->get()
            ->filter(fn (StockDeduction $d) => $this->businessDateInRange($branch, $d->posted_at, $from, $to));

        $quantities = [];
        $noRecipeItemIds = [];
        foreach ($deductions as $deduction) {
            $item = $deduction->orderItem;
            if ($item === null || $deduction->recipe_version_id === null) {
                if ($item !== null) {
                    $noRecipeItemIds[] = $item->id;
                }

                continue;
            }
            $required = [];
            $lines = RecipeVersionLine::withoutTenantScope()
                ->where('recipe_version_id', $deduction->recipe_version_id)
                ->get();
            foreach ($lines as $line) {
                $numerator = bcmul(
                    bcmul((string) $line->quantity_milli, (string) $item->qty),
                    (string) (10000 + $line->wastage_bp),
                );
                $required[$line->ingredient_id] = bcadd($required[$line->ingredient_id] ?? '0', $numerator);
            }
            $modifierIds = $item->modifiers->pluck('modifier_id')->filter()->all();
            if ($modifierIds !== []) {
                $effects = ModifierRecipeEffect::withoutTenantScope()
                    ->where('recipe_version_id', $deduction->recipe_version_id)
                    ->whereIn('modifier_id', $modifierIds)
                    ->get();
                foreach ($effects as $effect) {
                    $delta = bcmul(
                        bcmul((string) $effect->quantity_milli, (string) $item->qty),
                        '10000',
                    );
                    if ($effect->effect_type !== 'add') {
                        $delta = '-'.$delta;
                    }
                    $required[$effect->ingredient_id] = bcadd($required[$effect->ingredient_id] ?? '0', $delta);
                }
            }
            foreach ($required as $ingredientId => $numerator) {
                // Net modifier effects clamp at zero once per
                // item, matching the deduction engine.
                if (bccomp($numerator, '0') > 0) {
                    $quantities[$ingredientId] = bcadd($quantities[$ingredientId] ?? '0', $numerator);
                }
            }
        }

        // Served items with no deduction row at all (served
        // before the stock engine): cost unknown, flagged.
        $servedWithout = OrderItem::withoutTenantScope()
            ->where('order_items.tenant_id', $branch->tenant_id)
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.branch_id', $branch->id)
            ->where('order_items.fulfilment_status', 'served')
            ->whereNotNull('order_items.served_at')
            ->where('order_items.served_at', '>=', $this->periodStartInstant($branch, $from))
            ->where('order_items.served_at', '<', $this->periodEndInstant($branch, $to))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('stock_deductions')
                ->whereColumn('stock_deductions.order_item_id', 'order_items.id'))
            ->get(['order_items.id', 'order_items.served_at'])
            ->filter(fn ($item) => $this->businessDateInRange(
                $branch,
                CarbonImmutable::parse((string) $item->served_at),
                $from,
                $to,
            ))
            ->count();

        return [
            'quantities' => $quantities,
            'no_recipe_item_count' => count($noRecipeItemIds),
            'no_recipe_item_ids' => $noRecipeItemIds,
            'served_without_deduction_count' => $servedWithout,
        ];
    }

    /**
     * Unresolved shortage quantity per ingredient as of
     * period end (resolved after the period still counts).
     *
     * @return array<int, string>
     */
    private function unresolvedShortages(Branch $branch, string $to): array
    {
        $periodEnd = $this->periodEndInstant($branch, $to);
        $shortages = StockShortage::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('created_at', '<', $periodEnd)
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>=', $periodEnd))
            ->get(['ingredient_id', 'quantity_milli']);

        $result = [];
        foreach ($shortages as $shortage) {
            $result[$shortage->ingredient_id] = bcadd(
                $result[$shortage->ingredient_id] ?? '0',
                (string) $shortage->quantity_milli,
            );
        }

        return $result;
    }

    /**
     * Net food sales and itemised sales-side figures.
     * Each invoice's VAT policy snapshot decides the food
     * net: exclusive VAT sits outside the subtotal, inclusive
     * VAT is allocated between discounted food and service
     * charge and its food share is excluded. Refunds reduce
     * sales on their refund business date; the food share of
     * a refund is proportional to that ex-VAT food net over
     * invoice total, allocated cumulatively per invoice so a
     * full refund returns exactly the food net. Refunded
     * item cost is allocated cumulatively per item across
     * every covering invoice and every earlier refund, so
     * split shares and partial refunds in different periods
     * sum to the deduction exactly — an odd paisa rounds
     * once in the cumulative total, never once per period.
     *
     * @param  list<int>  $noRecipeItemIds
     * @return array<string, int|null>
     */
    private function sales(Branch $branch, string $from, string $to, array $noRecipeItemIds): array
    {
        $invoices = Invoice::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('business_date', '>=', $from)
            ->where('business_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->where('status', '!=', 'voided')
            ->get();
        $gross = (int) $invoices->sum('subtotal_minor');
        $discounts = (int) $invoices->sum('discount_minor');
        $inclusiveVatExcluded = (int) $invoices->sum(
            fn (Invoice $invoice) => $this->invoiceFoodVatPaisa($invoice),
        );

        $refunds = Refund::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('status', 'paid')
            ->whereNotNull('paid_at')
            // Exact period-end instant: a refund at the next
            // business date's cutoff belongs to that date,
            // while one a second before it belongs here. All
            // earlier refunds load for cumulative allocation.
            ->where('paid_at', '<', $this->periodEndInstant($branch, $to))
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get();
        $invoiceById = Invoice::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->whereIn('id', $refunds->pluck('invoice_id')->unique())
            ->get()
            ->keyBy('id');

        $refundedFoodShare = 0;
        // Exact cumulative allocated cost per item as a
        // reduced bcmath fraction [numerator, denominator],
        // over every refund up to period end. The period
        // figure is the rounded cumulative at period end
        // minus the rounded cumulative before the period,
        // per item — cumulative proportional rounding, like
        // batch allocations.
        $itemAllocatedFraction = [];
        $itemAllocatedBaseline = [];
        $itemDeductionCostCache = [];
        $itemFoodNetCache = [];
        $invoiceItemFoodCache = [];
        $refundedItemCostKnown = true;
        $cumulativeByInvoice = [];
        foreach ($refunds as $refund) {
            $invoice = $invoiceById->get($refund->invoice_id);
            if ($invoice === null || $invoice->status === 'voided' || $invoice->total_minor <= 0) {
                continue;
            }
            $foodNet = $this->invoiceFoodNetPaisa($invoice);
            $before = $cumulativeByInvoice[$invoice->id] ?? 0;
            // Refund limits should already cap this at the
            // invoice total; cap again so corrupt/legacy rows
            // can never return more than the food net.
            $after = min(
                (int) $invoice->total_minor,
                $before + max(0, (int) $refund->amount_minor),
            );
            $cumulativeByInvoice[$invoice->id] = $after;
            $inPeriod = $this->businessDateInRange($branch, $refund->paid_at, $from, $to);
            if ($inPeriod) {
                $shareBefore = $this->roundHalfUpDivInt(
                    bcmul((string) $before, (string) $foodNet),
                    (string) $invoice->total_minor,
                );
                $shareAfter = $this->roundHalfUpDivInt(
                    bcmul((string) $after, (string) $foodNet),
                    (string) $invoice->total_minor,
                );
                $refundedFoodShare += $shareAfter - $shareBefore;
            }

            // Allocated refunded-item cost (refunds carry no
            // item detail): each item's deduction cost is
            // first allocated across every live invoice
            // covering the item — even-split shares each
            // carry the whole item, so the full deduction
            // must land exactly once across shares — then
            // each refund takes its exact proportion of this
            // invoice's allocated part. Earlier refunds are
            // processed too: they form the cumulative
            // baseline this period's rounding subtracts.
            $refundIncrement = $after - $before;
            if ($refundIncrement > 0 && $foodNet > 0) {
                $contributions = $this->refundedItemCostContributions(
                    $branch, $invoice, $foodNet, $refundIncrement,
                    $itemDeductionCostCache, $itemFoodNetCache, $invoiceItemFoodCache,
                );
                if ($inPeriod && $contributions['unknown']) {
                    $refundedItemCostKnown = false;
                }
                foreach ($contributions['items'] as $itemId => $fraction) {
                    if ($inPeriod && ! array_key_exists($itemId, $itemAllocatedBaseline)) {
                        $baseline = $itemAllocatedFraction[$itemId] ?? ['0', '1'];
                        $itemAllocatedBaseline[$itemId] = $this->roundHalfUpDivInt(
                            $baseline[0],
                            $baseline[1],
                        );
                    }
                    $itemAllocatedFraction[$itemId] = $this->addFraction(
                        $itemAllocatedFraction[$itemId] ?? ['0', '1'],
                        $fraction,
                    );
                }
            }
        }
        $refundedItemCostAllocated = 0;
        foreach ($itemAllocatedBaseline as $itemId => $baseline) {
            $cumulative = $itemAllocatedFraction[$itemId];
            $refundedItemCostAllocated += $this->roundHalfUpDivInt($cumulative[0], $cumulative[1])
                - $baseline;
        }

        // Complimentary items: every live invoice line for
        // the item nets to zero; their deduction cost is
        // itemised (cost with no sales).
        $complimentaryCost = 0;
        $complimentaryKnown = true;
        $lineRows = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.tenant_id', $branch->tenant_id)
            ->where('invoices.branch_id', $branch->id)
            ->where('invoices.business_date', '>=', $from)
            ->where('invoices.business_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->where('invoices.status', '!=', 'voided')
            ->whereNotNull('invoice_lines.order_item_id')
            ->orderBy('invoices.id')
            ->orderBy('invoice_lines.id')
            ->get([
                'invoice_lines.id',
                'invoice_lines.invoice_id',
                'invoice_lines.order_item_id',
                'invoice_lines.line_total_minor',
                'invoice_lines.discount_minor',
                'invoices.subtotal_minor',
                'invoices.discount_minor as invoice_discount_minor',
                'invoices.service_charge_minor',
                'invoices.vat_minor',
                'invoices.vat_mode_snapshot',
            ]);
        // No-recipe revenue is ex-VAT too: allocate each
        // invoice's food net across its lines by line net, so
        // inclusive VAT never inflates the flagged revenue.
        $noRecipeRevenue = 0;
        foreach ($lineRows->groupBy('invoice_id') as $invoiceLines) {
            $first = $invoiceLines->first();
            $foodNet = $this->foodNetPaisa(
                (int) $first->subtotal_minor,
                (int) $first->invoice_discount_minor,
                (int) $first->service_charge_minor,
                (int) $first->vat_minor,
                (string) $first->vat_mode_snapshot,
            );
            $weights = $invoiceLines
                ->map(fn ($line) => max(0, (int) $line->line_total_minor - (int) $line->discount_minor))
                ->all();
            $allocated = $this->allocatePaisa($foodNet, $weights);
            foreach ($invoiceLines->values() as $index => $line) {
                if (in_array((int) $line->order_item_id, $noRecipeItemIds, true)) {
                    $noRecipeRevenue += $allocated[$index];
                }
            }
        }
        foreach ($lineRows->groupBy('order_item_id') as $itemId => $lines) {
            $net = $lines->sum(fn ($l) => (int) $l->line_total_minor - (int) $l->discount_minor);
            if ($net > 0) {
                continue;
            }
            $deduction = StockDeduction::withoutTenantScope()
                ->where('order_item_id', $itemId)
                ->first();
            if ($deduction === null) {
                continue;
            }
            if ($deduction->total_cost_paisa === null) {
                $complimentaryKnown = false;
            } else {
                $complimentaryCost += (int) $deduction->total_cost_paisa;
            }
        }

        return [
            'gross_food_subtotal_paisa' => $gross,
            'discounts_paisa' => $discounts,
            'inclusive_vat_excluded_paisa' => $inclusiveVatExcluded,
            'refunded_food_share_paisa' => $refundedFoodShare,
            'net_food_sales_paisa' => $gross - $discounts - $inclusiveVatExcluded - $refundedFoodShare,
            'complimentary_item_cost_paisa' => $complimentaryKnown ? $complimentaryCost : null,
            'refunded_item_cost_allocated_paisa' => $refundedItemCostKnown
                ? $refundedItemCostAllocated
                : null,
            'no_recipe_revenue_paisa' => $noRecipeRevenue,
        ];
    }

    /**
     * One refund's exact allocated item-cost contributions
     * per order item, as reduced bcmath fractions
     * [numerator, denominator] of paisa. The refund takes
     * its exact proportion (refund increment over invoice
     * total) of this invoice's allocated part of each
     * item's deduction (line food over the item's food
     * across every live covering invoice), so cumulative
     * rounding across shares, partial refunds and periods
     * lands the deduction exactly once. An item whose
     * deduction cost is unknown (no deduction row, no
     * recipe, or unknown-cost batches) contributes nothing
     * and flags unknown — never silently zero — while known
     * items on the same refund still accumulate.
     *
     * @param  array<int, int|null>  $itemDeductionCostCache
     * @param  array<int, int>  $itemFoodNetCache
     * @param  array<int, array<int, int>>  $invoiceItemFoodCache
     * @return array{items: array<int, array{0: string, 1: string}>, unknown: bool}
     */
    private function refundedItemCostContributions(
        Branch $branch,
        Invoice $invoice,
        int $foodNet,
        int $refundIncrement,
        array &$itemDeductionCostCache,
        array &$itemFoodNetCache,
        array &$invoiceItemFoodCache,
    ): array {
        if (! array_key_exists($invoice->id, $invoiceItemFoodCache)) {
            $lines = DB::table('invoice_lines')
                ->where('invoice_id', $invoice->id)
                ->orderBy('id')
                ->get(['order_item_id', 'line_total_minor', 'discount_minor']);
            $weights = $lines
                ->map(fn ($line) => max(0, (int) $line->line_total_minor - (int) $line->discount_minor))
                ->all();
            $allocated = $this->allocatePaisa($foodNet, $weights);

            $lineFoodByItem = [];
            foreach ($lines->values() as $index => $line) {
                if ($line->order_item_id === null) {
                    continue;
                }
                $itemId = (int) $line->order_item_id;
                $lineFoodByItem[$itemId] = ($lineFoodByItem[$itemId] ?? 0) + $allocated[$index];
            }
            $invoiceItemFoodCache[$invoice->id] = $lineFoodByItem;
        }

        $items = [];
        $unknown = false;
        foreach ($invoiceItemFoodCache[$invoice->id] as $itemId => $lineFood) {
            if ($lineFood === 0) {
                continue;
            }
            if (! array_key_exists($itemId, $itemDeductionCostCache)) {
                $deductions = StockDeduction::withoutTenantScope()
                    ->where('order_item_id', $itemId)
                    ->get();
                $itemDeductionCostCache[$itemId] = $deductions->isEmpty()
                    || $deductions->contains(
                        fn (StockDeduction $d) => $d->total_cost_paisa === null
                            || $d->recipe_version_id === null,
                    )
                    ? null
                    : (int) $deductions->sum('total_cost_paisa');
            }
            $deductionCost = $itemDeductionCostCache[$itemId];
            if ($deductionCost === null) {
                $unknown = true;

                continue;
            }
            if (! array_key_exists($itemId, $itemFoodNetCache)) {
                $itemFoodNetCache[$itemId] = $this->itemFoodNetAcrossLiveInvoices($branch, $itemId);
            }
            // The refunded invoice itself is live, so the
            // denominator covers at least this line's food.
            $totalItemFood = max($lineFood, $itemFoodNetCache[$itemId]);
            $items[$itemId] = $this->reduceFraction(
                bcmul(
                    bcmul((string) $deductionCost, (string) $refundIncrement),
                    (string) $lineFood,
                ),
                bcmul((string) $invoice->total_minor, (string) $totalItemFood),
            );
        }

        return ['items' => $items, 'unknown' => $unknown];
    }

    /**
     * Exact bcmath fraction addition, reduced, so cumulative
     * refund allocation never truncates a sub-paisa term.
     *
     * @param  array{0: string, 1: string}  $a
     * @param  array{0: string, 1: string}  $b
     * @return array{0: string, 1: string}
     */
    private function addFraction(array $a, array $b): array
    {
        return $this->reduceFraction(
            bcadd(bcmul($a[0], $b[1]), bcmul($b[0], $a[1])),
            bcmul($a[1], $b[1]),
        );
    }

    /** @return array{0: string, 1: string} */
    private function reduceFraction(string $numerator, string $denominator): array
    {
        if (bccomp($numerator, '0') === 0) {
            return ['0', '1'];
        }
        $gcd = $this->bcGcd($numerator, $denominator);

        return [bcdiv($numerator, $gcd, 0), bcdiv($denominator, $gcd, 0)];
    }

    private function bcGcd(string $a, string $b): string
    {
        $a = bccomp($a, '0') < 0 ? bcsub('0', $a) : $a;
        $b = bccomp($b, '0') < 0 ? bcsub('0', $b) : $b;
        while (bccomp($b, '0') !== 0) {
            [$a, $b] = [$b, bcmod($a, $b)];
        }

        return $a;
    }

    /**
     * Ex-VAT food revenue allocated to one order item across
     * every live (non-voided) invoice covering it at this
     * branch — the denominator that stops split shares from
     * each allocating the item's full deduction cost.
     */
    private function itemFoodNetAcrossLiveInvoices(Branch $branch, int $itemId): int
    {
        $invoiceIds = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.tenant_id', $branch->tenant_id)
            ->where('invoices.branch_id', $branch->id)
            ->where('invoices.status', '!=', 'voided')
            ->where('invoice_lines.order_item_id', $itemId)
            ->distinct()
            ->pluck('invoices.id');
        $invoices = Invoice::withoutTenantScope()
            ->whereIn('id', $invoiceIds)
            ->get()
            ->keyBy('id');

        $total = 0;
        foreach ($invoices as $liveInvoice) {
            $lines = DB::table('invoice_lines')
                ->where('invoice_id', $liveInvoice->id)
                ->orderBy('id')
                ->get(['order_item_id', 'line_total_minor', 'discount_minor']);
            $weights = $lines
                ->map(fn ($line) => max(0, (int) $line->line_total_minor - (int) $line->discount_minor))
                ->all();
            $allocated = $this->allocatePaisa($this->invoiceFoodNetPaisa($liveInvoice), $weights);
            foreach ($lines->values() as $index => $line) {
                if ((int) ($line->order_item_id ?? 0) === $itemId) {
                    $total += $allocated[$index];
                }
            }
        }

        return $total;
    }

    /** Ex-VAT food net for one issued invoice snapshot. */
    private function invoiceFoodNetPaisa(Invoice $invoice): int
    {
        return $this->foodNetPaisa(
            (int) $invoice->subtotal_minor,
            (int) $invoice->discount_minor,
            (int) $invoice->service_charge_minor,
            (int) $invoice->vat_minor,
            (string) $invoice->vat_mode_snapshot,
        );
    }

    /** Food share of inclusive VAT; exclusive VAT is outside food. */
    private function invoiceFoodVatPaisa(Invoice $invoice): int
    {
        $discountedFood = max(0, (int) $invoice->subtotal_minor - (int) $invoice->discount_minor);

        return $discountedFood - $this->invoiceFoodNetPaisa($invoice);
    }

    private function foodNetPaisa(
        int $subtotal,
        int $discount,
        int $serviceCharge,
        int $vat,
        string $vatModeSnapshot,
    ): int {
        $discountedFood = max(0, $subtotal - $discount);
        if ($vatModeSnapshot !== 'inclusive' || $discountedFood === 0 || $vat <= 0) {
            return $discountedFood;
        }

        // Recorded VAT was extracted from discounted food +
        // service. Largest-remainder allocation between those
        // two bases makes food ex-VAT + service ex-VAT + VAT
        // reconcile to the issued total for every invoice,
        // including each split share on its own snapshot.
        $foodVat = $this->allocatePaisa($vat, [$discountedFood, max(0, $serviceCharge)])[0];

        return max(0, $discountedFood - $foodVat);
    }

    /**
     * Largest-remainder paisa allocation with bcmath, so
     * parts always sum to the amount being allocated.
     *
     * @param  array<int, int>  $weights
     * @return list<int>
     */
    private function allocatePaisa(int $amount, array $weights): array
    {
        $weights = array_map(fn (int $weight) => max(0, $weight), array_values($weights));
        $totalWeight = array_sum($weights);
        if ($amount <= 0 || $totalWeight === 0) {
            return array_fill(0, count($weights), 0);
        }

        $parts = [];
        $remainders = [];
        $allocated = 0;
        foreach ($weights as $index => $weight) {
            $exact = bcmul((string) $amount, (string) $weight);
            $parts[$index] = $this->toInt(bcdiv($exact, (string) $totalWeight, 0));
            $remainders[$index] = bcmod($exact, (string) $totalWeight);
            $allocated += $parts[$index];
        }
        $order = array_keys($remainders);
        usort($order, function (int $a, int $b) use ($remainders) {
            $byRemainder = bccomp($remainders[$b], $remainders[$a]);

            return $byRemainder !== 0 ? $byRemainder : $a <=> $b;
        });
        for ($i = 0, $leftover = $amount - $allocated; $i < $leftover; $i++) {
            $parts[$order[$i % count($order)]]++;
        }

        return $parts;
    }

    /**
     * Stock transferred out of this branch and not yet
     * received (or cancel-reversed) anywhere at period end,
     * from cumulative transfer movements per transfer.
     *
     * @return array{quantity_milli: int, value_paisa: int|null}
     */
    private function inTransit(Branch $branch, string $to): array
    {
        $movements = StockMovement::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->whereIn('type', ['transfer_out', 'transfer_in'])
            ->where('business_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->get(['branch_id', 'ingredient_id', 'type', 'quantity_milli', 'cost_paisa', 'reference_id']);

        $groups = [];
        foreach ($movements as $movement) {
            $key = $movement->reference_id.'|'.$movement->ingredient_id;
            $groups[$key] ??= ['source_branch_id' => null, 'quantity' => '0', 'value' => '0', 'unknown' => false];
            if ($movement->type === 'transfer_out') {
                $groups[$key]['source_branch_id'] = (int) $movement->branch_id;
            }
            $groups[$key]['quantity'] = bcadd($groups[$key]['quantity'], (string) $movement->quantity_milli);
            if ($movement->cost_paisa === null) {
                $groups[$key]['unknown'] = true;
            } else {
                $groups[$key]['value'] = bcadd($groups[$key]['value'], (string) $movement->cost_paisa);
            }
        }

        $quantity = '0';
        $value = '0';
        $unknown = false;
        foreach ($groups as $group) {
            if ($group['source_branch_id'] !== $branch->id || bccomp($group['quantity'], '0') >= 0) {
                continue;
            }
            $quantity = bcsub($quantity, $group['quantity']);
            $value = bcsub($value, $group['value']);
            $unknown = $unknown || $group['unknown'];
        }

        return [
            'quantity_milli' => $this->toInt($quantity),
            'value_paisa' => $unknown ? null : $this->toInt($value),
        ];
    }

    /**
     * Weighted-average closing cost, or price-history as-of
     * period end when nothing is on hand. Unknown-cost
     * closing stock has no reference (never diluted).
     *
     * @param  array<string, mixed>  $row
     */
    private function liveReferenceCostMicro(Branch $branch, string $to, array $row): ?int
    {
        $closingQuantity = is_string($row['closing_quantity_milli'])
            ? $row['closing_quantity_milli']
            : (string) $row['closing_quantity_milli'];
        if (bccomp($closingQuantity, '0') > 0) {
            if ($row['unknown_movements'] > 0) {
                return null;
            }
            $closingValue = is_string($row['closing_value_paisa'])
                ? $row['closing_value_paisa']
                : (string) ($row['known_closing_value_paisa'] ?? $row['closing_value_paisa']);
            if (bccomp($closingValue, '0') < 0) {
                return null;
            }

            return $this->roundHalfUpDivInt(
                bcmul($closingValue, '1000000000'),
                $closingQuantity,
            );
        }
        if (bccomp($closingQuantity, '0') < 0) {
            return null;
        }

        $history = PurchasePriceHistory::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('ingredient_id', $row['ingredient_id'])
            ->where('effective_at', '<', $this->periodEndInstant($branch, $to))
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->first();

        return $history?->unit_cost_micro;
    }

    private function periodClose(Branch $branch, string $from, string $to): ?FoodCostPeriodClose
    {
        return FoodCostPeriodClose::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('period_start', $from)
            ->where('period_end', $to)
            ->first();
    }

    /** @return EloquentCollection<int, CostSnapshot> */
    private function snapshots(Branch $branch, string $from, string $to): EloquentCollection
    {
        return CostSnapshot::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('period_start', $from)
            ->where('period_end', $to)
            ->orderBy('ingredient_id')
            ->get();
    }

    private function authorize(TenantMembership $actor, Branch $branch): void
    {
        if ($actor->tenant_id !== $branch->tenant_id
            || ! RolePermissions::allows($actor, 'reports.foodcost.view')
            || ($actor->branch_id !== null && (int) $actor->branch_id !== $branch->id)) {
            throw new AuthorizationException('Food-cost reports require owner, manager or accountant access to this branch.');
        }
    }

    /** @return array{0: string, 1: string} */
    private function validateRange(string $from, string $to): array
    {
        foreach ([$from, $to] as $date) {
            $parsed = CarbonImmutable::createFromFormat('Y-m-d', $date);
            if ($parsed === null || $parsed->toDateString() !== $date) {
                throw ValidationException::withMessages([
                    'period' => 'Food-cost period dates must be Y-m-d business dates.',
                ]);
            }
        }
        if ($from > $to) {
            throw ValidationException::withMessages([
                'period' => 'Food-cost period start must not be after its end.',
            ]);
        }
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366) {
            throw ValidationException::withMessages([
                'period' => 'Food-cost period must not exceed 367 business dates.',
            ]);
        }

        return [$from, $to];
    }

    /**
     * Read the whole report from one database snapshot on
     * PostgreSQL so a concurrent movement cannot tear the
     * figures; SQLite serialises writers already.
     */
    private function consistentRead(callable $callback): mixed
    {
        if (DB::transactionLevel() > 0) {
            return $callback();
        }

        return DB::transaction(function () use ($callback) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            return $callback();
        });
    }

    private function businessDateInRange(Branch $branch, mixed $at, string $from, string $to): bool
    {
        if ($at === null) {
            return false;
        }
        $date = BusinessDate::forBranch(
            $branch,
            $at instanceof CarbonImmutable ? $at : CarbonImmutable::parse((string) $at),
        );

        return $date >= $from && $date <= $to;
    }

    /** Start of the business date: that date at cutoff, UTC. */
    private function periodStartInstant(Branch $branch, string $from): CarbonImmutable
    {
        $tz = $branch->timezone ?: 'Asia/Dhaka';
        $cutoff = trim((string) ($branch->business_day_cutoff ?: '04:00:00'));
        if (strlen($cutoff) === 5) {
            $cutoff .= ':00';
        }

        return CarbonImmutable::parse($from.' '.substr($cutoff, 0, 8), $tz)->utc();
    }

    /** End of the business date: next calendar day at cutoff, UTC. */
    private function periodEndInstant(Branch $branch, string $to): CarbonImmutable
    {
        $nextDate = CarbonImmutable::parse($to)->addDay()->toDateString();

        return $this->periodStartInstant($branch, $nextDate);
    }

    /** Signed round-half-up division with bcmath, capped to int64. */
    private function roundHalfUpDivInt(string $numerator, string $denominator): int
    {
        $negative = bccomp($numerator, '0') < 0;
        $absolute = $negative ? bcsub('0', $numerator) : $numerator;
        $quotient = bcdiv($absolute, $denominator, 0);
        $remainder = bcmod($absolute, $denominator);
        if (bccomp(bcmul($remainder, '2'), $denominator) >= 0) {
            $quotient = bcadd($quotient, '1');
        }

        return $this->toInt($negative ? '-'.$quotient : $quotient);
    }

    private function percent(int $cost, int $netSales): string
    {
        $hundredths = $this->roundHalfUpDivInt(
            bcmul((string) $cost, '10000'),
            (string) $netSales,
        );
        $sign = $hundredths < 0 ? '-' : '';
        $absolute = abs($hundredths);

        return $sign.intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Exact milli quantity from a numerator over 10,000. */
    private function decimalMilli(string $numerator): string
    {
        $whole = bcdiv($numerator, '10000', 0);
        $remainder = (int) bcmod($numerator, '10000');
        if ($remainder === 0) {
            return $whole;
        }

        return $whole.'.'.rtrim(str_pad((string) $remainder, 4, '0', STR_PAD_LEFT), '0');
    }

    private function toInt(string $value): int
    {
        if (bccomp($value, (string) PHP_INT_MAX) > 0 || bccomp($value, (string) PHP_INT_MIN) < 0) {
            throw ValidationException::withMessages([
                'period' => 'Food-cost figures exceed the supported range.',
            ]);
        }

        return (int) $value;
    }
}
