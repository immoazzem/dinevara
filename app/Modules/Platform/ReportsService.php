<?php

namespace App\Modules\Platform;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Floor\Models\Branch;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Management reports (P2C-05): dashboard summary, financial
 * report by business date, item/category sales, peak-hour
 * analytics and payments — all branch-scoped and built from
 * issued financial records (voided invoices excluded).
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
            ->get();

        return [
            'gross_minor' => (int) $invoices->sum('total_minor'),
            'paid_minor' => (int) $invoices->sum('paid_minor_cache'),
            'balance_minor' => (int) $invoices->sum('balance_minor_cache'),
            'invoice_count' => $invoices->count(),
            'order_count' => $orders->count(),
            'online_orders' => $orders->where('channel', 'online')->count(),
            'average_ticket_minor' => $invoices->count() > 0 ? intdiv((int) $invoices->sum('total_minor'), $invoices->count()) : 0,
            'payments_by_method' => $this->paymentsByMethod($branch, $businessDate, $businessDate),
        ];
    }

    /** One row per business date in range. */
    public function financial(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return Invoice::query()
            ->where('branch_id', $branch->id)
            ->where('business_date', '>=', $from->toDateString())
            ->where('business_date', '<', $to->copy()->addDay()->toDateString())
            ->where('status', '!=', 'voided')
            ->selectRaw('business_date, COUNT(*) as invoices, SUM(subtotal_minor) as subtotal, SUM(discount_minor) as discount, SUM(service_charge_minor) as service, SUM(vat_minor) as vat, SUM(delivery_fee_minor) as delivery, SUM(loyalty_discount_minor) as loyalty_discount, SUM(total_minor) as total, SUM(paid_minor_cache) as paid, SUM(balance_minor_cache) as balance')
            ->groupBy('business_date')
            ->orderBy('business_date')
            ->get();
    }

    /** Item sales: quantity and revenue per product (non-voided lines). */
    public function itemSales(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.branch_id', $branch->id)
            ->where('orders.business_date', '>=', $from->toDateString())
            ->where('orders.business_date', '<', $to->copy()->addDay()->toDateString())
            ->whereNull('order_items.voided_at')
            ->selectRaw('order_items.product_id, order_items.name_snapshot_en, order_items.name_snapshot_bn, SUM(order_items.qty) as qty, SUM(order_items.line_total_minor) as revenue')
            ->groupBy('order_items.product_id', 'order_items.name_snapshot_en', 'order_items.name_snapshot_bn')
            ->orderByDesc('revenue')
            ->get();
    }

    /** Category rollup of item sales. */
    public function categorySales(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->join('categories', 'categories.id', '=', 'products.category_id')
            ->where('orders.branch_id', $branch->id)
            ->where('orders.business_date', '>=', $from->toDateString())
            ->where('orders.business_date', '<', $to->copy()->addDay()->toDateString())
            ->whereNull('order_items.voided_at')
            ->selectRaw('categories.name_en, categories.name_bn, SUM(order_items.qty) as qty, SUM(order_items.line_total_minor) as revenue')
            ->groupBy('categories.name_en', 'categories.name_bn')
            ->orderByDesc('revenue')
            ->get();
    }

    /** Orders and revenue by hour of day (placed_at, local time). */
    public function peakHours(Branch $branch, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $orders = Order::query()
            ->where('branch_id', $branch->id)
            ->where('business_date', '>=', $from->toDateString())
            ->where('business_date', '<', $to->copy()->addDay()->toDateString())
            ->with('items')
            ->get();

        $byHour = collect(range(0, 23))->mapWithKeys(fn ($h) => [$h => ['hour' => $h, 'orders' => 0, 'revenue' => 0]]);
        foreach ($orders as $order) {
            $hour = (int) Carbon::parse((string) $order->placed_at)->format('G');
            $row = $byHour[$hour];
            $row['orders']++;
            $row['revenue'] += (int) $order->items->whereNull('voided_at')->sum('line_total_minor');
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

    /** Render rows as CSV text (header + rows). */
    public function csv(array $headers, iterable $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv === false ? '' : $csv;
    }
}
