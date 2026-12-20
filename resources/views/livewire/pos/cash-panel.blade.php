<div style="background:#fff; border:1px solid #d2d2d7; border-radius:16px; padding:20px; box-sizing:border-box;" data-testid="cash-register">
    <h2 style="font-size:17px; font-weight:600;">Cash register</h2>

    @if ($message)
        <div style="background:#f5f5f7; border:1px solid #d2d2d7; border-radius:12px; padding:10px 14px; margin-top:12px; font-size:14px;">{{ $message }}</div>
    @endif

    @if (! $canOpen && ! $canZReport)
        <p style="color:#6e6e73; font-size:14px; margin-top:12px;" data-testid="cash-restricted">Cash register operations are handled by a cashier or manager.</p>
    @elseif (! $session)
        @if ($canOpen)
        <label style="display:block; font-size:13px; color:#6e6e73; margin-top:14px;">Opening float (৳)</label>
        <input wire:model="openingFloat" inputmode="decimal" placeholder="e.g. 1000" style="width:100%; padding:10px 12px; border:1px solid #d2d2d7; border-radius:10px; font-size:15px;">
        <button wire:click="openRegister" style="width:100%; margin-top:10px; padding:12px; border-radius:999px; border:none; background:#0071e3; color:#fff; font-size:15px; cursor:pointer;">Open register</button>
        @endif
    @else
        <div style="font-size:14px; margin-top:12px;">
            <div style="display:flex; justify-content:space-between;"><span>Opening float</span><span>{{ $this->money($session->opening_float_minor) }}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Expected cash now</span><span>{{ $this->money($expectedCash) }}</span></div>
        </div>

        @if ($canMove)
        <h3 style="font-size:15px; font-weight:600; margin-top:18px;">Cash movement</h3>
        <div style="display:flex; gap:8px; margin-top:8px; flex-wrap:wrap;">
            @foreach (['in' => 'Cash in', 'out' => 'Cash out', 'drop' => 'Drop', 'payout' => 'Payout'] as $type => $label)
                <button wire:click="$set('movementType', '{{ $type }}')" style="flex:1; padding:8px; border-radius:999px; border:1px solid {{ $movementType === $type ? '#0071e3' : '#d2d2d7' }}; background:{{ $movementType === $type ? '#0071e3' : '#fff' }}; color:{{ $movementType === $type ? '#fff' : '#1d1d1f' }}; cursor:pointer; font-size:13px;">{{ $label }}</button>
            @endforeach
        </div>
        <input wire:model="movementAmount" inputmode="decimal" placeholder="Amount (৳)" style="width:100%; margin-top:10px; padding:10px 12px; border:1px solid #d2d2d7; border-radius:10px; font-size:15px;">
        <input wire:model="movementReason" placeholder="Reason" style="width:100%; margin-top:8px; padding:10px 12px; border:1px solid #d2d2d7; border-radius:10px; font-size:15px;">
        <button wire:click="recordMovement" style="width:100%; margin-top:10px; padding:12px; border-radius:999px; border:1px solid #0071e3; background:#fff; color:#0071e3; font-size:14px; cursor:pointer;">Record movement</button>
        @endif

        @if ($canCount || $canClose)
        <h3 style="font-size:15px; font-weight:600; margin-top:18px;">Close register</h3>
        @if ($session->counted_cash_minor !== null)
            <p style="font-size:13px; color:#6e6e73;">Count recorded: {{ $this->money($session->counted_cash_minor) }}@if (! $canClose) — awaiting manager close.@endif</p>
        @endif
        <input wire:model="countedCash" inputmode="decimal" placeholder="Counted cash (৳)" style="width:100%; padding:10px 12px; border:1px solid #d2d2d7; border-radius:10px; font-size:15px;">
        @if ($canCount && ! $canClose)
            <button wire:click="recordCount" style="width:100%; margin-top:10px; padding:12px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; font-size:14px; cursor:pointer;">Record count</button>
        @endif
        @if ($canClose)
            <button wire:click="closeRegister" style="width:100%; margin-top:10px; padding:12px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; font-size:14px; cursor:pointer;">Close & reconcile</button>
        @endif
        @endif
    @endif

    @if ($zReport)
        <h3 style="font-size:15px; font-weight:600; margin-top:20px;" data-testid="z-report">Z-report · {{ $zReport['business_date'] }}</h3>
        <div style="font-size:14px;">
            <div style="display:flex; justify-content:space-between;"><span>Invoices issued</span><span>{{ $zReport['invoices_issued'] }}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Subtotal</span><span>{{ $this->money($zReport['gross_subtotal_minor']) }}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Discounts</span><span>{{ $this->money($zReport['discounts_minor']) }}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Service charge</span><span>{{ $this->money($zReport['service_charge_minor']) }}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>VAT</span><span>{{ $this->money($zReport['vat_minor']) }}</span></div>
            <div style="display:flex; justify-content:space-between; font-weight:600;"><span>Net total</span><span>{{ $this->money($zReport['net_total_minor']) }}</span></div>
            <div style="display:flex; justify-content:space-between;"><span>Collected</span><span>{{ $this->money($zReport['collected_minor']) }}</span></div>
            @foreach ($zReport['payments_by_method'] as $method => $row)
                <div style="display:flex; justify-content:space-between; color:#6e6e73;"><span>{{ ucfirst($method) }} × {{ $row['count'] }}</span><span>{{ $this->money($row['amount_minor']) }}</span></div>
            @endforeach
            @foreach ($zReport['cash_sessions'] as $cashSession)
                <div style="display:flex; justify-content:space-between; color:#6e6e73;"><span>Register #{{ $cashSession['register_id'] }} ({{ $cashSession['status'] }})</span><span>expected {{ $this->money($cashSession['expected_cash_minor']) }}@if ($cashSession['variance_minor'] !== null), variance {{ $this->money($cashSession['variance_minor']) }}@endif</span></div>
            @endforeach
        </div>
    @endif
</div>
