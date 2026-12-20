@php
    $bn = $locale !== 'en';
    $money = fn ($minor) => '৳'.number_format($minor / 100, 2);
    $invoice = $order->invoices->first();
    $steps = ['placed' => $bn ? 'অর্ডার পেয়েছি' : 'Order received', 'preparing' => $bn ? 'তৈরি হচ্ছে' : 'Preparing', 'ready' => $bn ? 'প্রস্তুত' : 'Ready', 'completed' => $order->type === 'delivery' ? ($bn ? 'ডেলিভারি হয়েছে' : 'Delivered') : ($bn ? 'পিকআপ হয়েছে' : 'Picked up')];
    $current = $order->order_status === 'completed' ? 'completed' : $order->fulfilment_status;
    $orderOf = array_keys($steps);
    $currentIdx = array_search($current, $orderOf, true);
    if ($currentIdx === false) { $currentIdx = 0; }
@endphp
<div class="mx-auto max-w-2xl" wire:poll.10s>
    <header class="flex items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ $bn ? 'অর্ডার ট্র্যাকিং' : 'Order tracking' }}</h1>
            <p class="mt-1 text-sm opacity-70">{{ $bn ? 'অর্ডার' : 'Order' }} #{{ $order->id }} · {{ $order->branch->name }} · {{ $order->placed_at?->format('d M Y, h:i A') }}</p>
        </div>
        <div class="flex overflow-hidden rounded-full border border-[var(--line)] text-sm">
            <button type="button" wire:click="setLocale('bn')" class="px-3 py-1.5 {{ $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">বাংলা</button>
            <button type="button" wire:click="setLocale('en')" class="px-3 py-1.5 {{ ! $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">EN</button>
        </div>
    </header>

    <section class="mt-6 rounded-2xl border border-[var(--line)] bg-white p-5">
        <ol class="space-y-3">
            @foreach ($steps as $key => $label)
                @php $idx = array_search($key, $orderOf, true); @endphp
                <li class="flex items-center gap-3">
                    <span class="flex h-8 w-8 items-center justify-center rounded-full text-sm font-bold {{ $idx <= $currentIdx ? 'bg-[var(--accent)] text-white' : 'bg-neutral-100' }}">{{ $idx <= $currentIdx ? '✓' : $idx + 1 }}</span>
                    <span class="{{ $idx <= $currentIdx ? 'font-semibold' : 'opacity-60' }}">{{ $label }}</span>
                </li>
            @endforeach
        </ol>
        @if ($order->type === 'delivery')
            <p class="mt-4 text-sm opacity-80">{{ $bn ? 'ডেলিভারি ঠিকানা:' : 'Delivering to:' }} {{ $order->delivery_address }}@if ($order->deliveryZone) · {{ $bn ? ($order->deliveryZone->name_bn ?? $order->deliveryZone->name_en) : $order->deliveryZone->name_en }}@endif</p>
        @endif
    </section>

    <section class="mt-4 rounded-2xl border border-[var(--line)] bg-white p-5">
        <h2 class="font-bold">{{ $bn ? 'আপনার অর্ডার' : 'Your order' }}</h2>
        <ul class="mt-3 space-y-2 text-sm">
            @foreach ($order->items as $item)
                <li class="flex justify-between gap-3">
                    <span>{{ $item->qty }} × {{ $bn ? $item->name_snapshot_bn : $item->name_snapshot_en }}</span>
                    <span>{{ $money($item->line_total_minor) }}</span>
                </li>
            @endforeach
        </ul>
        @if ($invoice)
            <div class="mt-3 space-y-1 border-t border-[var(--line)] pt-3 text-sm">
                <div class="flex justify-between"><span>{{ $bn ? 'সাবটোটাল' : 'Subtotal' }}</span><span>{{ $money($invoice->subtotal_minor) }}</span></div>
                @if ($invoice->delivery_fee_minor > 0)
                    <div class="flex justify-between"><span>{{ $bn ? 'ডেলিভারি চার্জ' : 'Delivery fee' }}</span><span>{{ $money($invoice->delivery_fee_minor) }}</span></div>
                @endif
                <div class="flex justify-between font-bold"><span>{{ $bn ? 'মোট' : 'Total' }}</span><span>{{ $money($invoice->total_minor) }}</span></div>
                <div class="flex justify-between"><span>{{ $bn ? 'বাকি' : 'Balance due' }}</span><span>{{ $money($invoice->balance_minor_cache) }}</span></div>
            </div>
        @endif
    </section>
</div>
