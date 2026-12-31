@php
    $bn = $locale !== 'en';
    $money = fn ($minor) => '৳'.number_format($minor / 100, 2);
    $liveInvoices = $order->liveInvoices();
    $invoice = $liveInvoices->first();
    $agg = fn ($field) => (int) $liveInvoices->sum($field);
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
            <button type="button" wire:click="setLocale('bn')" class="min-h-[44px] px-3 py-1.5 {{ $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">বাংলা</button>
            <button type="button" wire:click="setLocale('en')" class="min-h-[44px] px-3 py-1.5 {{ ! $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">EN</button>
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
            @php
                $otherDiscount = max(0, $agg('discount_minor') - $agg('loyalty_discount_minor'));
                // Mixed VAT modes (QA round 6 P2): policy-A
                // historical + new invoices can carry different
                // snapshotted modes after a settings change, so
                // VAT is summed per mode — never labelled by the
                // first invoice alone.
                $vatExclusive = (int) $liveInvoices->where('vat_mode_snapshot', '!=', 'inclusive')->sum('vat_minor');
                $vatInclusive = (int) $liveInvoices->where('vat_mode_snapshot', 'inclusive')->sum('vat_minor');
            @endphp
            <div class="mt-3 space-y-1 border-t border-[var(--line)] pt-3 text-sm" data-testid="tracking-breakdown">
                <div class="flex justify-between gap-3" data-kind="subtotal" data-amount="{{ $agg('subtotal_minor') }}"><span>{{ $bn ? 'সাবটোটাল' : 'Subtotal' }}</span><span class="tabular-nums">{{ $money($agg('subtotal_minor')) }}</span></div>
                @if ($otherDiscount > 0)
                    <div class="flex justify-between gap-3" data-kind="discount" data-amount="{{ $otherDiscount }}"><span>{{ $bn ? 'ছাড়' : 'Discount' }}</span><span class="tabular-nums">−{{ $money($otherDiscount) }}</span></div>
                @endif
                @if ($agg('loyalty_discount_minor') > 0)
                    <div class="flex justify-between gap-3" data-kind="loyalty" data-amount="{{ $agg('loyalty_discount_minor') }}"><span>{{ $bn ? 'লয়ালটি ছাড়' : 'Loyalty discount' }} ({{ $agg('loyalty_points_redeemed') }} {{ $bn ? 'পয়েন্ট' : 'pts' }})</span><span class="tabular-nums">−{{ $money($agg('loyalty_discount_minor')) }}</span></div>
                @endif
                @if ($agg('service_charge_minor') > 0)
                    <div class="flex justify-between gap-3" data-kind="service" data-amount="{{ $agg('service_charge_minor') }}"><span>{{ $bn ? 'সার্ভিস চার্জ' : 'Service charge' }}</span><span class="tabular-nums">{{ $money($agg('service_charge_minor')) }}</span></div>
                @endif
                @if ($vatExclusive > 0)
                    <div class="flex justify-between gap-3" data-kind="vat-exclusive" data-amount="{{ $vatExclusive }}"><span>{{ $bn ? 'ভ্যাট' : 'VAT' }}</span><span class="tabular-nums">+{{ $money($vatExclusive) }}</span></div>
                @endif
                @if ($vatInclusive > 0)
                    <div class="flex justify-between gap-3" data-kind="vat-inclusive" data-amount="{{ $vatInclusive }}"><span>{{ $bn ? 'ভ্যাট (অন্তর্ভুক্ত)' : 'VAT (included)' }}</span><span class="tabular-nums">{{ $money($vatInclusive) }}</span></div>
                @endif
                @if ($agg('delivery_fee_minor') > 0)
                    <div class="flex justify-between gap-3" data-kind="delivery" data-amount="{{ $agg('delivery_fee_minor') }}"><span>{{ $bn ? 'ডেলিভারি চার্জ' : 'Delivery fee' }}</span><span class="tabular-nums">{{ $money($agg('delivery_fee_minor')) }}</span></div>
                @endif
                <div class="flex justify-between gap-3 border-t border-[var(--line)] pt-2 font-bold" data-kind="total" data-amount="{{ $agg('total_minor') }}"><span>{{ $bn ? 'মোট' : 'Total' }}</span><span class="tabular-nums">{{ $money($agg('total_minor')) }}</span></div>
                @if ($agg('paid_minor_cache') > 0)
                    <div class="flex justify-between gap-3"><span>{{ $bn ? 'পরিশোধিত' : 'Paid' }}</span><span class="tabular-nums">{{ $money($agg('paid_minor_cache')) }}</span></div>
                @endif
                @php $creditApplied = (int) $liveInvoices->sum(fn ($i) => $i->netCreditAppliedMinor()); @endphp
                @if ($creditApplied > 0)
                    <div class="flex justify-between gap-3"><span>{{ $bn ? 'ক্রেডিট প্রয়োগ' : 'Credit applied' }}</span><span class="tabular-nums">{{ $money($creditApplied) }}</span></div>
                @endif
                <div class="flex justify-between gap-3" data-kind="balance" data-amount="{{ $agg('balance_minor_cache') }}"><span>{{ $bn ? 'বাকি' : 'Balance due' }}</span><span class="tabular-nums">{{ $money($agg('balance_minor_cache')) }}</span></div>
            </div>
        @endif
    </section>
</div>
