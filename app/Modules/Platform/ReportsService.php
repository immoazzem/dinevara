<?php

namespace App\Modules\Platform;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Models\Refund;
use App\Modules\Floor\Models\Branch;
use App\Modules\Ordering\Models\Order;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Management reports (P2C-05, corrective pass).
 *
 * Sales figures derive from issued financial records only:
 * invoice lines of non-voided invoices, net of line discounts
 * and of paid refunds allocated back across the invoice's lines
 * (largest-remainder, integer paisa). Item, category and
 * financial reports therefore reconcile exactly:
 *   Σ item net revenue = Σ (invoice subtotal − discount) − refunded food share
 *
 * Split bills: even-split invoice lines repeat the order item
 * (with its full quantity, for receipt display) on every share
 * invoice while the money is allocated across shares. Item and
 * category reporting therefore count each order item's physical
 * quantity exactly once (first non-voided line wins) while
 * revenue sums the allocated line amounts. Refunds reduce
 * revenue, never quantity: the items were sold.
 *
 * Two refund attributions, deliberately distinct:
 *  - Sale-date reporting (item/category revenue, peak-hour
 *    sales): a paid refund is netted against the original
 *    invoice's business date/hour, so a day's sales show what
 *    was ultimately kept from that day's trading.
 *  - Refund-date reporting (dashboard and financial "refunded"
 *    column): a paid refund is grouped by the business date
 *    on which it was paid, using the branch timezone and
 *    business-day cutoff (default 04:00) — a refund paid at
 *    02:00 local belongs to the previous business date.
 * Over any range covering both the sale and its refund the two
 * attributions reconcile to the same totals; per-date rows may
 * differ by timing, which is the point of showing both.
 *
 * Placed-order analytics (order counts by hour) are reported
 * separately from sales revenue and exclude cancelled orders.
 * Hours are branch-local (branch timezone, default Asia/Dhaka).
 */
class ReportsService
{
    public function dashboard(Branch $branch, CarbonInterface $businessDate): array
    {
        $invoices = Invoice::query()
            ->where('branch_id', $branch->id)
            ->whereDate('business_date', $businessDate)
            ->where('status', '!=', 'voided')
            ->get();

        $orders = Order::query()
            ->where('branch_id', $branch->id)
            ->whereDate('business_date', $businessDate)
            ->where('order_status', '!=', 'cancelled')
            ->get();

        $refunded = (int) $this->refundsByBusinessDate($branch, $businessDate, $businessDate)
            ->get($businessDate->toDateString(), collect())
            ->sum('amount_minor');

        $gross = (int) $invoices->sum('total_minor');
        $components = $this->settlementComponentsByDate($branch, $businessDate, $businessDate)
            ->get($businessDate->toDateString(), ['credit_applied' => 0, 'written_off' => 0]);

        return [
            'gross_minor' => $gross,
            'refunded_minor' => $refunded,
            'net_minor' => $gross - $refunded,
            // Collected cash only; credit/write-off settlement
            // is reported separately, never as collections.
            'paid_minor' => (int) $invoices->sum('paid_minor_cache'),
            'credit_applied_minor' => (int) $components['credit_applied'],
            'written_off_minor' => (int) $components['written_off'],
            'balance_minor' => (int) $invoices->sum('balance_minor_cache'),
            'invoice_count' => $invoices->count(),
            'order_count' => $orders->count(),
            'online_orders' => $orders->where('channel', 'online')->count(),
            'average_ticket_minor' => $invoices->count() > 0 ? intdiv($gross, $invoices->count()) : 0,
            'payments_by_method' => $this->paymentsByMethod($branch, $businessDate, $businessDate),
        ];
    }

    /**
     * Paid refunds grouped by the business date they were paid
     * on (branch timezone + business-day cutoff), restricted to
     * business dates in [$from, $to]. The paid_at window is
     * widened by two days on each side so timezone/cutoff
     * shifts cannot drop a refund whose business date is in
     * range; grouping then decides membership exactly.
     *
     * @return Collection<string, \Illuminate\Database\Eloquent\Collection<int, Refund>>
     */
    private function refundsByBusinessDate(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        $grouped = Refund::query()
            ->where('branch_id', $branch->id)
            ->where('status', 'paid')
            ->where('paid_at', '>=', $from->copy()->subDays(2)->startOfDay())
            ->where('paid_at', '<', $to->copy()->addDays(3)->startOfDay())
            ->get()
            ->groupBy(fn (Refund $r) => BusinessDate::forBranch($branch, CarbonImmutable::parse((string) $r->paid_at)))
            ->filter(fn ($group, string $date) => $date >= $fromDate && $date <= $toDate);

        return collect($grouped->all());
    }

    /** One row per business date in range, with refunds paid that business date. */
    public function financial(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $rows = Invoice::query()
            ->where('branch_id', $branch->id)
            ->where('business_date', '>=', $from->toDateString())
            ->where('business_date', '<', $to->copy()->addDay()->toDateString())
            ->where('status', '!=', 'voided')
            ->selectRaw('business_date, COUNT(*) as invoices, SUM(subtotal_minor) as subtotal, SUM(discount_minor) as discount, SUM(service_charge_minor) as service, SUM(vat_minor) as vat, SUM(delivery_fee_minor) as delivery, SUM(loyalty_discount_minor) as loyalty_discount, SUM(total_minor) as total, SUM(paid_minor_cache) as paid, SUM(balance_minor_cache) as balance')
            ->groupBy('business_date')
            ->orderBy('business_date')
            ->get()
            ->keyBy(fn ($r) => Carbon::parse((string) $r->business_date)->toDateString());

        $refunds = $this->refundsByBusinessDate($branch, $from, $to);
        $components = $this->settlementComponentsByDate($branch, $from, $to);

        $dates = $rows->keys()->merge($refunds->keys())->merge($components->keys())->unique()->sort()->values();

        return $dates->map(function (string $date) use ($rows, $refunds, $components) {
            $row = $rows->get($date);
            $refunded = (int) ($refunds->get($date)?->sum('amount_minor') ?? 0);
            $total = (int) ($row->total ?? 0);
            $settlement = $components->get($date, ['credit_applied' => 0, 'written_off' => 0]);

            return (object) [
                'business_date' => $date,
                'invoices' => (int) ($row->invoices ?? 0),
                'subtotal' => (int) ($row->subtotal ?? 0),
                'discount' => (int) ($row->discount ?? 0),
                'service' => (int) ($row->service ?? 0),
                'vat' => (int) ($row->vat ?? 0),
                'delivery' => (int) ($row->delivery ?? 0),
                'loyalty_discount' => (int) ($row->loyalty_discount ?? 0),
                'total' => $total,
                'refunded' => $refunded,
                'net_total' => $total - $refunded,
                'paid' => (int) ($row->paid ?? 0),
                'credit_applied' => (int) $settlement['credit_applied'],
                'written_off' => (int) $settlement['written_off'],
                'balance' => (int) ($row->balance ?? 0),
            ];
        });
    }

    /**
     * Net credit-applied / written-off settlement grouped by
     * the invoice's business date (same attribution as the
     * paid/balance caches), Schema-guarded for rollback.
     *
     * @return Collection<string, array{credit_applied: int, written_off: int}>
     */
    private function settlementComponentsByDate(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $byDate = collect();
        $add = function (string $date, string $key, int $amount) use (&$byDate) {
            $row = $byDate->get($date, ['credit_applied' => 0, 'written_off' => 0]);
            $row[$key] += $amount;
            $byDate->put($date, $row);
        };
        $invoiceScope = fn ($query, string $table) => $query
            ->join('invoices', 'invoices.id', '=', $table.'.invoice_id')
            ->where('invoices.branch_id', $branch->id)
            ->where('invoices.status', '!=', 'voided')
            ->where('invoices.business_date', '>=', $from->toDateString())
            ->where('invoices.business_date', '<', $to->copy()->addDay()->toDateString());

        if (Schema::hasTable('credit_ledger_entries')) {
            $applied = $invoiceScope(DB::table('credit_ledger_entries'), 'credit_ledger_entries')
                ->where('credit_ledger_entries.entry_type', 'credit_applied')
                ->selectRaw('invoices.business_date as business_date, SUM(credit_ledger_entries.amount_minor) as amount')
                ->groupBy('invoices.business_date')->get();
            foreach ($applied as $row) {
                $add(Carbon::parse((string) $row->business_date)->toDateString(), 'credit_applied', (int) $row->amount);
            }
            $reversed = $invoiceScope(DB::table('credit_ledger_entries'), 'credit_ledger_entries')
                ->join('credit_ledger_entries as original', 'original.id', '=', 'credit_ledger_entries.reversal_of_id')
                ->where('credit_ledger_entries.entry_type', 'credit_reversed')
                ->where('original.entry_type', 'credit_applied')
                ->selectRaw('invoices.business_date as business_date, SUM(credit_ledger_entries.amount_minor) as amount')
                ->groupBy('invoices.business_date')->get();
            foreach ($reversed as $row) {
                $add(Carbon::parse((string) $row->business_date)->toDateString(), 'credit_applied', -(int) $row->amount);
            }
        }
        if (Schema::hasTable('outstanding_followups')) {
            $followups = $invoiceScope(DB::table('outstanding_followups'), 'outstanding_followups')
                ->whereIn('outstanding_followups.entry_type', ['writeoff', 'writeoff_reversal'])
                ->selectRaw("invoices.business_date as business_date, SUM(CASE WHEN outstanding_followups.entry_type = 'writeoff' THEN outstanding_followups.amount_minor ELSE -outstanding_followups.amount_minor END) as amount")
                ->groupBy('invoices.business_date')->get();
            foreach ($followups as $row) {
                $add(Carbon::parse((string) $row->business_date)->toDateString(), 'written_off', (int) $row->amount);
            }
        }

        return $byDate;
    }

    /**
     * Net revenue per invoice line: (line_total − line discount)
     * minus the line's share of the invoice's paid refunds.
     *
     * @return array<int, int> invoice_line_id => net revenue minor
     */
    private function netLineRevenue(Branch $branch, CarbonInterface $from, CarbonInterface $to): array
    {
        $lines = InvoiceLine::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.branch_id', $branch->id)
            ->where('invoices.business_date', '>=', $from->toDateString())
            ->where('invoices.business_date', '<', $to->copy()->addDay()->toDateString())
            ->where('invoices.status', '!=', 'voided')
            ->select('invoice_lines.*')
            ->get();

        $refundedByInvoice = Refund::query()
            ->whereIn('invoice_id', $lines->pluck('invoice_id')->unique())
            ->where('status', 'paid')
            ->selectRaw('invoice_id, SUM(amount_minor) as refunded')
            ->groupBy('invoice_id')
            ->pluck('refunded', 'invoice_id');

        $net = [];
        foreach ($lines->groupBy('invoice_id') as $invoiceId => $invoiceLines) {
            $lineNets = $invoiceLines->map(fn (InvoiceLine $l) => max(0, (int) $l->line_total_minor - (int) $l->discount_minor))->all();
            $refunded = (int) ($refundedByInvoice[$invoiceId] ?? 0);
            // Refunds cover the whole invoice total (food + service
            // + VAT + delivery); the food share is proportional to
            // line net over the invoice's food net + charges. Use
            // the invoice total as denominator via its lines plus
            // charges stored on the invoice row.
            $invoice = Invoice::query()->find($invoiceId);
            $foodNet = array_sum($lineNets);
            $foodShareOfRefund = 0;
            if ($refunded > 0 && $invoice !== null && $invoice->total_minor > 0 && $foodNet > 0) {
                $foodShareOfRefund = intdiv($refunded * $foodNet, (int) $invoice->total_minor);
            }
            $refundShares = $foodShareOfRefund > 0
                ? array_map(fn (Money $m) => $m->minor, Money::of($foodShareOfRefund)->allocate($lineNets))
                : array_fill(0, count($lineNets), 0);

            foreach ($invoiceLines->values() as $i => $line) {
                $net[$line->id] = $lineNets[$i] - $refundShares[$i];
            }
        }

        return $net;
    }

    /** Item sales from valid invoice lines (net of discounts and refunds). */
    public function itemSales(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $net = $this->netLineRevenue($branch, $from, $to);

        /** @var iterable<object{line_id: int, order_item_id: int, product_id: int, name_snapshot_en: string, name_snapshot_bn: string, qty: int}> $lines */
        $lines = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->join('order_items', 'order_items.id', '=', 'invoice_lines.order_item_id')
            ->where('invoices.branch_id', $branch->id)
            ->where('invoices.business_date', '>=', $from->toDateString())
            ->where('invoices.business_date', '<', $to->copy()->addDay()->toDateString())
            ->where('invoices.status', '!=', 'voided')
            ->select('invoice_lines.id as line_id', 'invoice_lines.order_item_id', 'order_items.product_id', 'order_items.name_snapshot_en', 'order_items.name_snapshot_bn', 'invoice_lines.qty')
            ->get();

        /** @var array<string, array{product_id: int, name_snapshot_en: string, name_snapshot_bn: string, qty: int, revenue: int}> $grouped */
        $grouped = [];
        // Even-split invoices repeat an order item (full qty) on
        // every share; count its physical quantity once while
        // revenue sums each share's allocated amount.
        $countedItems = [];
        foreach ($lines as $line) {
            $key = $line->product_id.'|'.$line->name_snapshot_en.'|'.$line->name_snapshot_bn;
            $grouped[$key] ??= [
                'product_id' => (int) $line->product_id,
                'name_snapshot_en' => (string) $line->name_snapshot_en,
                'name_snapshot_bn' => (string) $line->name_snapshot_bn,
                'qty' => 0,
                'revenue' => 0,
            ];
            if (! isset($countedItems[(int) $line->order_item_id])) {
                $countedItems[(int) $line->order_item_id] = true;
                $grouped[$key]['qty'] += (int) $line->qty;
            }
            $grouped[$key]['revenue'] += $net[(int) $line->line_id] ?? 0;
        }

        return collect($grouped)
            ->map(fn (array $row) => (object) $row)
            ->sortByDesc('revenue')
            ->values();
    }

    /** Category rollup of net item sales. */
    public function categorySales(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $net = $this->netLineRevenue($branch, $from, $to);

        /** @var iterable<object{line_id: int, order_item_id: int, name_en: string, name_bn: string, qty: int}> $lines */
        $lines = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->join('order_items', 'order_items.id', '=', 'invoice_lines.order_item_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->join('categories', 'categories.id', '=', 'products.category_id')
            ->where('invoices.branch_id', $branch->id)
            ->where('invoices.business_date', '>=', $from->toDateString())
            ->where('invoices.business_date', '<', $to->copy()->addDay()->toDateString())
            ->where('invoices.status', '!=', 'voided')
            ->select('invoice_lines.id as line_id', 'invoice_lines.order_item_id', 'categories.name_en', 'categories.name_bn', 'invoice_lines.qty')
            ->get();

        /** @var array<string, array{name_en: string, name_bn: string, qty: int, revenue: int}> $grouped */
        $grouped = [];
        $countedItems = [];
        foreach ($lines as $line) {
            $key = $line->name_en.'|'.$line->name_bn;
            $grouped[$key] ??= [
                'name_en' => (string) $line->name_en,
                'name_bn' => (string) $line->name_bn,
                'qty' => 0,
                'revenue' => 0,
            ];
            if (! isset($countedItems[(int) $line->order_item_id])) {
                $countedItems[(int) $line->order_item_id] = true;
                $grouped[$key]['qty'] += (int) $line->qty;
            }
            $grouped[$key]['revenue'] += $net[(int) $line->line_id] ?? 0;
        }

        return collect($grouped)
            ->map(fn (array $row) => (object) $row)
            ->sortByDesc('revenue')
            ->values();
    }

    /**
     * Peak hours in branch-local time: placed-order counts
     * (cancelled excluded) alongside sales revenue from invoices
     * issued in that hour, net of paid refunds.
     */
    public function peakHours(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $tz = $branch->timezone ?: 'Asia/Dhaka';

        $byHour = collect(range(0, 23))->mapWithKeys(fn ($h) => [$h => ['hour' => $h, 'orders' => 0, 'revenue' => 0, 'placed_revenue' => 0]]);

        $orders = Order::query()
            ->where('branch_id', $branch->id)
            ->where('business_date', '>=', $from->toDateString())
            ->where('business_date', '<', $to->copy()->addDay()->toDateString())
            ->where('order_status', '!=', 'cancelled')
            ->with('items')
            ->get();

        foreach ($orders as $order) {
            $hour = (int) Carbon::parse((string) $order->placed_at)->setTimezone($tz)->format('G');
            $row = $byHour[$hour];
            $row['orders']++;
            $row['placed_revenue'] += (int) $order->items->whereNull('voided_at')->sum('line_total_minor');
            $byHour[$hour] = $row;
        }

        $invoices = Invoice::query()
            ->where('branch_id', $branch->id)
            ->where('business_date', '>=', $from->toDateString())
            ->where('business_date', '<', $to->copy()->addDay()->toDateString())
            ->where('status', '!=', 'voided')
            ->with('refunds')
            ->get();

        foreach ($invoices as $invoice) {
            $hour = (int) Carbon::parse((string) $invoice->issued_at)->setTimezone($tz)->format('G');
            $refunded = (int) $invoice->refunds->where('status', 'paid')->sum('amount_minor');
            $row = $byHour[$hour];
            $row['revenue'] += (int) $invoice->total_minor - $refunded;
            $byHour[$hour] = $row;
        }

        return $byHour->values()->map(fn ($r) => (object) $r);
    }

    public function paymentsByMethod(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return Payment::query()
            ->where('branch_id', $branch->id)
            ->where('business_date', '>=', $from->toDateString())
            ->where('business_date', '<', $to->copy()->addDay()->toDateString())
            ->where('status', 'captured')
            ->selectRaw('method, COUNT(*) as payments, SUM(amount_minor) as total')
            ->groupBy('method')
            ->orderBy('method')
            ->get();
    }

    /** Render rows as CSV text (header + rows), formula-injection safe. */
    public function csv(array $headers, iterable $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($cell) => $this->csvSafe($cell), (array) $row));
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv === false ? '' : $csv;
    }

    private function csvSafe(mixed $cell): mixed
    {
        if (is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$cell;
        }

        return $cell;
    }
}
