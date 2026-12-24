@php $money = fn ($minor) => '৳'.number_format($minor / 100, 2); @endphp
<div class="mx-auto w-full max-w-6xl">
    <h1 class="text-2xl font-bold tracking-tight">Online orders — {{ $branch->name }}</h1>
    <p class="mt-1 text-sm opacity-70">Pickup and delivery orders for today. Kitchen progress flows through the KDS.</p>

    @if ($notice)
        <div class="mt-4 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" role="status">{{ $notice }}</div>
    @endif

    <div class="mt-5 space-y-3">
        @forelse ($orders as $order)
            @php $liveInvoices = $order->liveInvoices(); $invoiceTotal = (int) $liveInvoices->sum('total_minor'); $invoiceBalance = (int) $liveInvoices->sum('balance_minor_cache'); @endphp
            <article class="rounded-2xl border border-[var(--line)] bg-white p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="font-semibold">Order #{{ $order->id }} · {{ $order->type === 'delivery' ? 'Delivery' : 'Pickup' }}</h2>
                        <p class="text-sm opacity-70">{{ $order->placed_at?->format('h:i A') }} · {{ $order->customer?->name ?? $order->guest_name }} · {{ $order->customer?->phone ?? $order->guest_phone }}</p>
                        <p class="text-sm">Status: <strong>{{ $order->order_status }}</strong> · Kitchen: <strong>{{ $order->fulfilment_status }}</strong>
                            @if ($liveInvoices->isNotEmpty()) · Total {{ $money($invoiceTotal) }} · Balance {{ $money($invoiceBalance) }}@endif
                        </p>
                        @if ($order->type === 'delivery')
                            <p class="text-sm opacity-80">{{ $order->delivery_address }}@if ($order->deliveryZone) · {{ $order->deliveryZone->name_en }}@endif</p>
                        @endif
                    </div>
                    <div class="flex gap-2">
                        @if ($invoiceBalance > 0)
                            <button type="button" wire:click="collectCash({{ $order->id }})" class="min-h-[44px] rounded-xl bg-[var(--accent)] px-3 py-2 text-sm font-semibold text-white">Collect cash</button>
                        @endif
                        @if ($order->order_status !== 'completed')
                            <button type="button" wire:click="complete({{ $order->id }})" class="min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2 text-sm font-semibold">{{ $order->type === 'delivery' ? 'Mark delivered' : 'Mark picked up' }}</button>
                        @endif
                    </div>
                </div>
                <ul class="mt-2 space-y-1 text-sm">
                    @foreach ($order->items as $item)
                        <li>{{ $item->qty }} × {{ $item->name_snapshot_en }} — {{ $item->fulfilment_status }}</li>
                    @endforeach
                </ul>
            </article>
        @empty
            <p class="rounded-2xl border border-[var(--line)] bg-white p-5 text-sm opacity-70">No online orders today yet.</p>
        @endforelse
    </div>
</div>
