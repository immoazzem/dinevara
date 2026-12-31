<?php

namespace App\Modules\Platform\Livewire;

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\RolePermissions;
use App\Modules\Platform\ReportsService;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Management dashboard and reports (P2C-05): financial summary,
 * item/category sales, peak hours, payments, CSV exports.
 * Restricted to reports.view roles (owner/manager/accountant).
 */
#[Layout('layouts.staff-wide')]
class ReportsDashboard extends Component
{
    public string $from = '';

    public string $to = '';

    public string $tab = 'dashboard'; // dashboard | financial | items | peak | payments

    public function mount(): void
    {
        $this->authorizeReports();
        $today = BusinessDate::forBranch($this->branch());
        $this->from = Carbon::parse($today)->subDays(6)->toDateString();
        $this->to = $today;
    }

    private function authorizeReports(): void
    {
        if (! RolePermissions::allows(app(TenantContext::class)->membership(), 'reports.view')) {
            abort(403);
        }
    }

    private function branch(): Branch
    {
        return app(TenantContext::class)->branch() ?? Branch::query()->where('slug', 'main')->firstOrFail();
    }

    /** Validated report range; invalid input falls back to today. */
    private function range(): array
    {
        $today = BusinessDate::forBranch($this->branch());
        $from = $this->parseDate($this->from) ?? Carbon::parse($today);
        $to = $this->parseDate($this->to) ?? Carbon::parse($today);
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }
        // Bound the range so a stray date cannot scan years.
        if ($from->diffInDays($to) > 366) {
            $from = $to->copy()->subDays(366);
        }

        return [$from, $to];
    }

    private function parseDate(string $value): ?Carbon
    {
        try {
            return Carbon::createFromFormat('Y-m-d', $value)?->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    public function setTab(string $tab): void
    {
        $this->authorizeReports();
        $this->tab = in_array($tab, ['dashboard', 'financial', 'items', 'peak', 'payments'], true) ? $tab : 'dashboard';
    }

    public function exportCsv(string $report): StreamedResponse
    {
        $this->authorizeReports();
        $branch = $this->branch();
        $service = app(ReportsService::class);
        [$from, $to] = $this->range();
        $money = fn ($minor) => number_format(((int) $minor) / 100, 2, '.', '');

        [$headers, $rows, $name] = match ($report) {
            'financial' => [
                ['Business date', 'Invoices', 'Subtotal', 'Discount', 'Service', 'VAT', 'Delivery', 'Loyalty discount', 'Total', 'Refunded', 'Net total', 'Paid', 'Credit applied', 'Written off', 'Balance'],
                $service->financial($branch, $from, $to)->map(fn ($r) => [
                    (string) $r->business_date, $r->invoices, $money($r->subtotal), $money($r->discount), $money($r->service), $money($r->vat), $money($r->delivery), $money($r->loyalty_discount), $money($r->total), $money($r->refunded), $money($r->net_total), $money($r->paid), $money($r->credit_applied), $money($r->written_off), $money($r->balance),
                ]),
                'financial-report',
            ],
            'items' => [
                ['Item', 'Quantity', 'Revenue'],
                $service->itemSales($branch, $from, $to)->map(fn ($r) => [$r->name_snapshot_en, $r->qty, $money($r->revenue)]),
                'item-sales',
            ],
            'peak' => [
                ['Hour (branch time)', 'Orders placed', 'Placed value', 'Sales revenue (net)'],
                $service->peakHours($branch, $from, $to)->map(fn ($r) => [sprintf('%02d:00', $r->hour), $r->orders, $money($r->placed_revenue), $money($r->revenue)]),
                'peak-hours',
            ],
            default => [
                ['Method', 'Payments', 'Total'],
                $service->paymentsByMethod($branch, $from, $to)->map(fn ($r) => [$r->method, $r->payments, $money($r->total)]),
                'payments',
            ],
        };

        $csv = $service->csv($headers, $rows);

        return response()->streamDownload(function () use ($csv) {
            echo $csv;
        }, $name.'-'.$this->from.'-to-'.$this->to.'.csv', ['Content-Type' => 'text/csv']);
    }

    public function render()
    {
        $this->authorizeReports();
        $branch = $this->branch();
        $service = app(ReportsService::class);
        [$from, $to] = $this->range();

        return view('livewire.platform.reports-dashboard', [
            'branch' => $branch,
            'dashboard' => $service->dashboard($branch, $to),
            'financial' => $service->financial($branch, $from, $to),
            'items' => $service->itemSales($branch, $from, $to),
            'categories' => $service->categorySales($branch, $from, $to),
            'peak' => $service->peakHours($branch, $from, $to),
            'payments' => $service->paymentsByMethod($branch, $from, $to),
        ]);
    }
}
