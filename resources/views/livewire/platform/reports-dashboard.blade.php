@php $money = fn ($minor) => '৳'.number_format(((int) $minor) / 100, 2); @endphp
<div class="mx-auto max-w-5xl">
    <h1 class="text-2xl font-bold tracking-tight">Reports — {{ $branch->name }}</h1>

    <div class="mt-4 flex flex-wrap items-end gap-3">
        <label class="text-sm font-semibold">From
            <input type="date" wire:model="from" class="mt-1 block min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2">
        </label>
        <label class="text-sm font-semibold">To
            <input type="date" wire:model="to" class="mt-1 block min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2">
        </label>
        <div class="flex gap-2">
            @foreach (['dashboard' => 'Dashboard', 'financial' => 'Financial', 'items' => 'Item sales', 'peak' => 'Peak hours', 'payments' => 'Payments'] as $key => $label)
                <button type="button" wire:click="setTab('{{ $key }}')" class="min-h-[44px] rounded-full px-4 py-2 text-sm font-semibold {{ $tab === $key ? 'bg-[var(--accent)] text-white' : 'border border-[var(--line)] bg-white' }}">{{ $label }}</button>
            @endforeach
        </div>
    </div>

    @if ($tab === 'dashboard')
        <div class="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['Gross sales (today)', $money($dashboard['gross_minor'])],
                ['Collected', $money($dashboard['paid_minor'])],
                ['Outstanding', $money($dashboard['balance_minor'])],
                ['Average ticket', $money($dashboard['average_ticket_minor'])],
                ['Invoices', $dashboard['invoice_count']],
                ['Orders', $dashboard['order_count']],
                ['Online orders', $dashboard['online_orders']],
            ] as [$label, $value])
                <div class="rounded-2xl border border-[var(--line)] bg-white p-4">
                    <p class="text-sm opacity-70">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-bold">{{ $value }}</p>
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
            <table class="w-full text-left text-sm">
                <thead><tr class="border-b border-[var(--line)]">
                    @foreach (['Date', 'Invoices', 'Subtotal', 'Discount', 'Service', 'VAT', 'Delivery', 'Total', 'Paid', 'Balance'] as $h)<th class="px-3 py-2">{{ $h }}</th>@endforeach
                </tr></thead>
                <tbody>
                    @forelse ($financial as $r)
                        <tr class="border-b border-[var(--line)]">
                            <td class="px-3 py-2">{{ $r->business_date }}</td><td class="px-3 py-2">{{ $r->invoices }}</td>
                            <td class="px-3 py-2">{{ $money($r->subtotal) }}</td><td class="px-3 py-2">{{ $money($r->discount) }}</td>
                            <td class="px-3 py-2">{{ $money($r->service) }}</td><td class="px-3 py-2">{{ $money($r->vat) }}</td>
                            <td class="px-3 py-2">{{ $money($r->delivery) }}</td><td class="px-3 py-2 font-semibold">{{ $money($r->total) }}</td>
                            <td class="px-3 py-2">{{ $money($r->paid) }}</td><td class="px-3 py-2">{{ $money($r->balance) }}</td>
                        </tr>
                    @empty
                        <tr><td class="px-3 py-4 opacity-70" colspan="10">No invoices in this range.</td></tr>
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
            <ul class="mt-3 space-y-1 text-sm">
                @foreach ($peak as $r)
                    <li class="flex items-center gap-3">
                        <span class="w-14">{{ sprintf('%02d:00', $r->hour) }}</span>
                        <span class="h-4 rounded bg-[var(--accent)]" style="width: {{ (int) ($r->orders / $max * 240) }}px"></span>
                        <span>{{ $r->orders }} orders · {{ $money($r->revenue) }}</span>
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
