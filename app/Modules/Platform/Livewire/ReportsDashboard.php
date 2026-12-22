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
#[Layout('layouts.staff')]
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
        $from = Carbon::parse($this->from);
        $to = Carbon::parse($this->to);
        $money = fn ($minor) => number_format(((int) $minor) / 100, 2, '.', '');

        [$headers, $rows, $name] = match ($report) {
            'financial' => [
                ['Business date', 'Invoices', 'Subtotal', 'Discount', 'Service', 'VAT', 'Delivery', 'Loyalty discount', 'Total', 'Paid', 'Balance'],
                $service->financial($branch, $from, $to)->map(fn ($r) => [
                    (string) $r->business_date, $r->invoices, $money($r->subtotal), $money($r->discount), $money($r->service), $money($r->vat), $money($r->delivery), $money($r->loyalty_discount), $money($r->total), $money($r->paid), $money($r->balance),
                ]),
                'financial-report',
            ],
            'items' => [
                ['Item', 'Quantity', 'Revenue'],
                $service->itemSales($branch, $from, $to)->map(fn ($r) => [$r->name_snapshot_en, $r->qty, $money($r->revenue)]),
                'item-sales',
            ],
            'peak' => [
                ['Hour', 'Orders', 'Revenue'],
                $service->peakHours($branch, $from, $to)->map(fn ($r) => [sprintf('%02d:00', $r->hour), $r->orders, $money($r->revenue)]),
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
        $from = Carbon::parse($this->from);
        $to = Carbon::parse($this->to);

        return view('livewire.platform.reports-dashboard', [
            'branch' => $branch,
            'dashboard' => $service->dashboard($branch, Carbon::parse($this->to)),
            'financial' => $service->financial($branch, $from, $to),
            'items' => $service->itemSales($branch, $from, $to),
            'categories' => $service->categorySales($branch, $from, $to),
            'peak' => $service->peakHours($branch, $from, $to),
            'payments' => $service->paymentsByMethod($branch, $from, $to),
        ]);
    }
}
