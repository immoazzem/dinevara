@php $money = fn ($minor) => '৳'.number_format(((int) $minor) / 100, 2); @endphp
<div class="w-full">
    <h1 class="text-2xl font-bold tracking-tight">Reports — {{ $branch->name }}</h1>

    <div class="mt-4 flex flex-wrap items-end gap-3">
        <label class="text-sm font-semibold">From
            <input type="date" wire:model="from" class="mt-1 block min-h-[44px] rounded-xl border border-[var(--line)] bg-white px-3 py-2">
        </label>
        <label class="text-sm font-semibold">To
            <input type="date" wire:model="to" class="mt-1 block min-h-[44px] rounded-xl border border-[var(--line)] bg-white px-3 py-2">
        </label>
        <div class="flex flex-wrap gap-2" role="tablist" aria-label="Report sections">
            @foreach (['dashboard' => 'Dashboard', 'financial' => 'Financial', 'items' => 'Item sales', 'peak' => 'Peak hours', 'payments' => 'Payments'] as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="setTab('{{ $key }}')" class="min-h-[44px] rounded-full px-4 py-2 text-sm font-semibold {{ $tab === $key ? 'bg-[var(--accent)] text-white shadow-sm' : 'border border-[var(--line)] bg-white text-neutral-800' }}">{{ $label }}</button>
            @endforeach
        </div>
    </div>

    @if ($tab === 'dashboard')
        <div class="mt-6 grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5" data-testid="report-stats">
            @foreach ([
                ['Gross sales (today)', $money($dashboard['gross_minor'])],
                ['Refunded (today)', $money($dashboard['refunded_minor'])],
                ['Net sales (today)', $money($dashboard['net_minor'])],
                ['Collected', $money($dashboard['paid_minor'])],
                ['Credit applied', $money($dashboard['credit_applied_minor'] ?? 0)],
                ['Written off', $money($dashboard['written_off_minor'] ?? 0)],
                ['Outstanding', $money($dashboard['balance_minor'])],
                ['Average ticket', $money($dashboard['average_ticket_minor'])],
                ['Invoices', $dashboard['invoice_count']],
                ['Orders', $dashboard['order_count']],
                ['Online orders', $dashboard['online_orders']],
            ] as [$label, $value])
                <div class="min-w-0 rounded-2xl border border-[var(--line)] bg-white p-4">
                    <p class="text-sm opacity-70">{{ $label }}</p>
                    <p class="mt-1 break-words text-xl font-bold tabular-nums sm:text-2xl" data-stat-value>{{ $value }}</p>
                </div>
            @endforeach
        </div>
        <div class="mt-4 rounded-2xl border border-[var(--line)] bg-white p-4">
            <h2 class="font-bold">Payments by method (today)</h2>
            <ul class="mt-2 space-y-1 text-sm">
                @forelse ($dashboard['payments_by_method'] as $p)
                    <li class="flex justify-between"><span class="capitalize">{{ $p->method }}</span><span>{{ $p->payments }} · {{ $money($p->total) }}</span></li>
                @empty
                    <li class="opacity-70">No payments yet today.</li>
                @endforelse
            </ul>
        </div>
    @elseif ($tab === 'financial')
        <div class="mt-6 overflow-x-auto rounded-2xl border border-[var(--line)] bg-white">
            <table class="w-full text-left text-sm tabular-nums">
                <thead><tr class="border-b border-[var(--line)]">
                    @foreach (['Date', 'Invoices', 'Subtotal', 'Discount', 'Service', 'VAT', 'Delivery', 'Total', 'Refunded', 'Net', 'Paid', 'Credit applied', 'Written off', 'Balance'] as $h)<th class="whitespace-nowrap px-3 py-2">{{ $h }}</th>@endforeach
                </tr></thead>
                <tbody>
                    @forelse ($financial as $r)
                        <tr class="border-b border-[var(--line)]">
                            <td class="whitespace-nowrap px-3 py-2">{{ $r->business_date }}</td><td class="px-3 py-2">{{ $r->invoices }}</td>
                            <td class="whitespace-nowrap px-3 py-2">{{ $money($r->subtotal) }}</td><td class="whitespace-nowrap px-3 py-2">{{ $money($r->discount) }}</td>
                            <td class="whitespace-nowrap px-3 py-2">{{ $money($r->service) }}</td><td class="whitespace-nowrap px-3 py-2">{{ $money($r->vat) }}</td>
                            <td class="whitespace-nowrap px-3 py-2">{{ $money($r->delivery) }}</td><td class="whitespace-nowrap px-3 py-2 font-semibold">{{ $money($r->total) }}</td>
                            <td class="whitespace-nowrap px-3 py-2">{{ $money($r->refunded) }}</td><td class="whitespace-nowrap px-3 py-2 font-semibold">{{ $money($r->net_total) }}</td>
                            <td class="whitespace-nowrap px-3 py-2">{{ $money($r->paid) }}</td><td class="whitespace-nowrap px-3 py-2">{{ $money($r->credit_applied ?? 0) }}</td><td class="whitespace-nowrap px-3 py-2">{{ $money($r->written_off ?? 0) }}</td><td class="whitespace-nowrap px-3 py-2">{{ $money($r->balance) }}</td>
                        </tr>
                    @empty
                        <tr><td class="px-3 py-4 opacity-70" colspan="14">No invoices in this range.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <button type="button" wire:click="exportCsv('financial')" class="mt-3 min-h-[44px] rounded-xl border border-[var(--line)] bg-white px-4 py-2 font-semibold">Export CSV</button>
    @elseif ($tab === 'items')
        <div class="mt-6 grid gap-4 lg:grid-cols-2">
            <div class="rounded-2xl border border-[var(--line)] bg-white p-4">
                <h2 class="font-bold">Item sales</h2>
                <ul class="mt-2 space-y-1 text-sm">
                    @forelse ($items as $r)
                        <li class="flex justify-between gap-3"><span>{{ $r->name_snapshot_en }}</span><span>{{ $r->qty }} · {{ $money($r->revenue) }}</span></li>
                    @empty
                        <li class="opacity-70">No sales in this range.</li>
                    @endforelse
                </ul>
                <button type="button" wire:click="exportCsv('items')" class="mt-3 min-h-[44px] rounded-xl border border-[var(--line)] px-4 py-2 font-semibold">Export CSV</button>
            </div>
            <div class="rounded-2xl border border-[var(--line)] bg-white p-4">
                <h2 class="font-bold">Category sales</h2>
                <ul class="mt-2 space-y-1 text-sm">
                    @forelse ($categories as $r)
                        <li class="flex justify-between gap-3"><span>{{ $r->name_en }}</span><span>{{ $r->qty }} · {{ $money($r->revenue) }}</span></li>
                    @empty
                        <li class="opacity-70">No sales in this range.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    @elseif ($tab === 'peak')
        <div class="mt-6 rounded-2xl border border-[var(--line)] bg-white p-4">
            <h2 class="font-bold">Peak hours</h2>
            @php $max = max(1, $peak->max('orders')); @endphp
            <p class="mt-1 text-sm opacity-70">Branch-local hours. Sales revenue is net of refunds; placed value is what customers ordered.</p>
            <ul class="mt-3 space-y-1 text-sm">
                @foreach ($peak as $r)
                    <li class="flex items-center gap-3">
                        <span class="w-14 shrink-0 tabular-nums">{{ sprintf('%02d:00', $r->hour) }}</span>
                        <span class="min-w-0 flex-1"><span class="block h-4 rounded bg-[var(--accent)]" style="width: {{ (int) ($r->orders / $max * 100) }}%"></span></span>
                        <span class="shrink-0 tabular-nums">{{ $r->orders }} orders · {{ $money($r->revenue) }} sales</span>
                    </li>
                @endforeach
            </ul>
            <button type="button" wire:click="exportCsv('peak')" class="mt-3 min-h-[44px] rounded-xl border border-[var(--line)] px-4 py-2 font-semibold">Export CSV</button>
        </div>
    @else
        <div class="mt-6 rounded-2xl border border-[var(--line)] bg-white p-4">
            <h2 class="font-bold">Payments by method</h2>
            <ul class="mt-2 space-y-1 text-sm">
                @forelse ($payments as $p)
                    <li class="flex justify-between"><span class="capitalize">{{ $p->method }}</span><span>{{ $p->payments }} · {{ $money($p->total) }}</span></li>
                @empty
                    <li class="opacity-70">No payments in this range.</li>
                @endforelse
            </ul>
            <button type="button" wire:click="exportCsv('payments')" class="mt-3 min-h-[44px] rounded-xl border border-[var(--line)] px-4 py-2 font-semibold">Export CSV</button>
        </div>
    @endif
</div>
