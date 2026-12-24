<div class="pos">
    <style>
        .pos { --ink:#1d1d1f; --muted:#6e6e73; --line:#d2d2d7; --soft:#f5f5f7; --blue:#0071e3; --red:#d70015; color:var(--ink); }
        .pos * { box-sizing:border-box; min-width:0; }
        .pos-head { display:flex; justify-content:space-between; align-items:flex-end; gap:12px; flex-wrap:wrap; margin-bottom:16px; }
        .pos-title { font-size:28px; font-weight:700; letter-spacing:-0.02em; margin:0; }
        .pos-sub { color:var(--muted); font-size:14px; margin:2px 0 0; }
        .pos-modes { display:flex; gap:8px; flex-wrap:wrap; }
        .pos-btn { padding:10px 18px; border-radius:999px; border:1px solid var(--line); background:#fff; color:var(--ink); font-size:15px; cursor:pointer; }
        .pos-btn.active { background:var(--blue); border-color:var(--blue); color:#fff; }
        .pos-btn.primary { background:var(--blue); border-color:var(--blue); color:#fff; width:100%; padding:14px; font-size:16px; }
        .pos-btn.primary:disabled { opacity:.4; cursor:default; }
        .pos-btn.ghost-blue { border-color:var(--blue); color:var(--blue); width:100%; padding:12px; }
        .pos-btn.danger { border-color:var(--red); color:var(--red); width:100%; padding:12px; }
        .pos-btn.small { padding:7px 12px; font-size:13px; }
        .pos-msg { background:var(--soft); border:1px solid var(--line); border-radius:12px; padding:12px 16px; margin-bottom:16px; font-size:15px; }
        .pos-grid { display:grid; grid-template-columns:1fr; gap:20px; align-items:start; }
        .pos-card { background:#fff; border:1px solid var(--line); border-radius:16px; padding:20px; }
        .pos-h2 { font-size:17px; font-weight:600; margin:0 0 10px; }
        .pos-h3 { font-size:15px; font-weight:600; margin:0; }
        .pos-tables { display:grid; grid-template-columns:repeat(auto-fill,minmax(96px,1fr)); gap:10px; margin-bottom:24px; }
        .pos-table { padding:16px 8px; border-radius:14px; border:1px solid var(--line); background:#fff; cursor:pointer; text-align:center; }
        .pos-table.active { border-color:var(--blue); background:#e8f2fd; }
        .pos-table .n { font-size:17px; font-weight:600; }
        .pos-table .s { font-size:12px; color:var(--muted); }
        .pos-cat { font-size:13px; font-weight:600; color:var(--muted); text-transform:uppercase; letter-spacing:.04em; margin:20px 0 8px; }
        .pos-menu { display:grid; grid-template-columns:repeat(auto-fill,minmax(150px,1fr)); gap:10px; }
        .pos-item { padding:14px; border-radius:14px; border:1px solid var(--line); background:#fff; cursor:pointer; text-align:left; width:100%; }
        .pos-item:hover { border-color:var(--blue); }
        .pos-item .bn { font-size:16px; font-weight:600; }
        .pos-item .en { font-size:13px; color:var(--muted); }
        .pos-item .pr { font-size:15px; margin-top:6px; font-weight:500; }
        .pos-picker { margin-top:24px; }
        .pos-chip { padding:10px 14px; border-radius:999px; border:1px solid var(--line); background:#fff; cursor:pointer; font-size:14px; }
        .pos-chip.active { background:var(--blue); border-color:var(--blue); color:#fff; }
        .pos-row { display:flex; justify-content:space-between; align-items:center; gap:8px; padding:10px 0; border-bottom:1px solid #f0f0f2; }
        .pos-row .grow { flex:1; }
        .pos-qty { display:flex; align-items:center; gap:6px; flex-wrap:wrap; justify-content:flex-end; }
        .pos-qty .qb { width:32px; height:32px; border-radius:999px; border:1px solid var(--line); background:#fff; cursor:pointer; }
        .pos-input { width:100%; padding:10px 12px; border:1px solid var(--line); border-radius:10px; font-size:15px; }
        .pos-label { display:block; font-size:13px; color:var(--muted); margin:10px 0 4px; }
        .pos-section { margin-top:20px; border-top:1px solid #f0f0f2; padding-top:16px; }
        .pos-paymethods { display:flex; gap:8px; margin-top:14px; }
        .pos-paymethods button { flex:1; padding:10px 4px; }
        .pos-lower { display:grid; grid-template-columns:1fr; gap:20px; margin-top:24px; align-items:start; }
        .pos-order { position:sticky; bottom:0; max-height:52vh; overflow-y:auto; box-shadow:0 -8px 24px rgba(0,0,0,.08); }
        @media (min-width:1024px) {
            .pos-grid { grid-template-columns:minmax(0,1fr) 400px; }
            .pos-order { position:sticky; top:20px; bottom:auto; max-height:calc(100vh - 40px); box-shadow:none; }
            .pos-lower { grid-template-columns:1fr 1fr; }
            .pos-menu { grid-template-columns:repeat(auto-fill,minmax(170px,1fr)); }
        }
        @media (max-width:480px) {
            .pos-title { font-size:23px; }
            .pos-menu { grid-template-columns:repeat(2,1fr); }
            .pos-card { padding:16px; }
            .pos-paymethods { flex-wrap:wrap; }
            .pos-paymethods button { flex:1 1 40%; }
        }
    </style>

    <div class="pos-head">
        <div>
            <h1 class="pos-title">Point of Sale</h1>
            <p class="pos-sub">Dine-in and takeaway ordering, billing and payment.</p>
        </div>
        <div class="pos-modes">
            <button wire:click="setMode('dine_in')" class="pos-btn {{ $mode === 'dine_in' ? 'active' : '' }}">Dine-in</button>
            <button wire:click="setMode('takeaway')" class="pos-btn {{ $mode === 'takeaway' ? 'active' : '' }}">Takeaway</button>
            <button wire:click="$toggle('showCash')" class="pos-btn {{ $showCash ? 'active' : '' }}">Cash register</button>
        </div>
    </div>

    @if ($message)
        <div class="pos-msg">{{ $message }}</div>
    @endif

    <div class="pos-grid">
        <div>
            @if ($mode === 'dine_in')
                <h2 class="pos-h2">Tables</h2>
                <div class="pos-tables">
                    @foreach ($tables as $table)
                        <button wire:click="selectTable({{ $table->id }})" class="pos-table {{ $tableId === $table->id ? 'active' : '' }}">
                            <div class="n">{{ $table->name }}</div>
                            <div class="s">{{ $table->status_cache === 'occupied' ? 'Occupied' : 'Free' }}</div>
                        </button>
                    @endforeach
                </div>
            @endif

            <h2 class="pos-h2">Menu</h2>
            @foreach ($menu as $category)
                <h3 class="pos-cat">{{ $category->name_bn }} · {{ $category->name_en }}</h3>
                <div class="pos-menu">
                    @foreach ($category->products as $product)
                        <button wire:click="addProduct({{ $product->id }})" class="pos-item">
                            <div class="bn">{{ $product->name_bn }}</div>
                            <div class="en">{{ $product->name_en }}</div>
                            <div class="pr">{{ $this->money($product->priceForBranch(app(\App\Modules\Tenancy\TenantContext::class)->branch())) }}</div>
                        </button>
                    @endforeach
                </div>
            @endforeach

            @if ($pickerProduct)
                <div class="pos-card pos-picker" data-testid="modifier-picker">
                    <h3 class="pos-h3">{{ $pickerProduct->name_bn }} — choose options</h3>
                    @foreach ($pickerGroups as $group)
                        <div style="margin-top:14px;">
                            <div style="font-size:14px; font-weight:600;">{{ $group->name_bn }} · {{ $group->name_en }}
                                <span style="color:#6e6e73; font-weight:400;">({{ $group->is_required ? 'required' : 'optional' }}, {{ $group->min_select }}–{{ $group->max_select }})</span>
                            </div>
                            <div style="display:flex; flex-wrap:wrap; gap:8px; margin-top:8px;">
                                @foreach ($group->modifiers as $modifier)
                                    @php $selected = in_array($modifier->id, $pickerSelection[$group->id] ?? [], true); @endphp
                                    <button wire:click="toggleModifier({{ $group->id }}, {{ $modifier->id }})" class="pos-chip {{ $selected ? 'active' : '' }}">
                                        {{ $modifier->name_bn }}@if ($modifier->price_delta_minor > 0) +{{ $this->money($modifier->price_delta_minor) }}@endif
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                    @if ($pickerError)
                        <div style="color:#d70015; font-size:14px; margin-top:12px;">{{ $pickerError }}</div>
                    @endif
                    <div style="display:flex; gap:10px; margin-top:18px; flex-wrap:wrap;">
                        <button wire:click="confirmPicker" class="pos-btn active">{{ $pickerLineIndex !== null ? 'Save options' : 'Add to order' }}</button>
                        <button wire:click="cancelPicker" class="pos-btn">Cancel</button>
                    </div>
                </div>
            @endif
        </div>

        <div class="pos-card pos-order" data-testid="order-panel">
            <h2 class="pos-h2">Current order</h2>
            @if ($session)
                <div style="font-size:13px; color:#6e6e73;">Table session #{{ $session->id }} · {{ $session->status }}</div>
            @elseif ($mode === 'takeaway')
                <div style="font-size:13px; color:#6e6e73;">Takeaway order</div>
            @endif

            @forelse ($cartLines as $line)
                <div class="pos-row">
                    <div class="grow">
                        <div style="font-size:15px; font-weight:500;">{{ $line['product']->name_bn }}</div>
                        @foreach ($line['modifiers'] as $modifier)
                            <div style="font-size:12px; color:#6e6e73;">+ {{ $modifier->name_bn }}</div>
                        @endforeach
                        <div style="font-size:12px; color:#6e6e73;">{{ $this->money($line['total']) }}</div>
                    </div>
                    <div class="pos-qty">
                        <button wire:click="changeQty({{ $line['index'] }}, -1)" class="qb">−</button>
                        <span style="min-width:20px; text-align:center;">{{ $line['qty'] }}</span>
                        <button wire:click="changeQty({{ $line['index'] }}, 1)" class="qb">+</button>
                        <button wire:click="editLine({{ $line['index'] }})" class="pos-btn small">Options</button>
                        <button wire:click="removeLine({{ $line['index'] }})" class="pos-btn small">Remove</button>
                    </div>
                </div>
            @empty
                <p style="color:#6e6e73; font-size:14px; padding:12px 0;">No items yet. Tap a menu item to add it.</p>
            @endforelse

            <div style="display:flex; justify-content:space-between; font-size:16px; font-weight:600; margin-top:14px;">
                <span>Total</span><span>{{ $this->money($cartTotal) }}</span>
            </div>

            <button wire:click="placeOrder" @disabled(empty($cartLines)) class="pos-btn primary" style="margin-top:14px;">Fire to kitchen</button>

            @if ($canCharge)
            <div class="pos-section" data-testid="billing-panel">
                <h3 class="pos-h3">Billing</h3>
                <label class="pos-label">Discount %</label>
                <input wire:model="discountPercent" inputmode="decimal" placeholder="0" class="pos-input">
                <div style="font-size:12px; color:#6e6e73; margin-top:4px;">Blank keeps any historical discount. An entered % (including 0) reprices deliberately — on mixed bills it applies to new items only.</div>
                <label class="pos-label" style="margin-top:10px;">Customer mobile (for loyalty)</label>
                <input wire:model="customerPhone" inputmode="tel" placeholder="01XXXXXXXXX" class="pos-input">
                <label class="pos-label" style="margin-top:10px;">Loyalty points to redeem (100 = ৳50)</label>
                <input wire:model="loyaltyPoints" inputmode="numeric" placeholder="0" class="pos-input">
                <button wire:click="bill" class="pos-btn ghost-blue" style="margin-top:10px;">Issue invoice</button>

                @if ($mode === 'dine_in' && $session)
                    <div style="display:flex; gap:8px; margin-top:10px;">
                        <input wire:model="splitCount" type="number" min="2" max="10" class="pos-input" style="width:80px;">
                        <button wire:click="splitEvenly" class="pos-btn" style="flex:1;">Split evenly</button>
                    </div>
                    @if ($sessionItems->isNotEmpty())
                        <div style="margin-top:12px;" data-testid="split-by-items">
                            <div style="font-size:13px; color:#6e6e73;">Split by items — assign each item to Guest 1 or 2:</div>
                            @foreach ($sessionItems as $item)
                                <div class="pos-row">
                                    <span style="font-size:14px;">{{ $item->name_snapshot_bn }} × {{ $item->qty }} · {{ $this->money($item->residual_minor ?? $item->line_total_minor) }}@if (($item->covered_minor ?? 0) > 0) <span style="color:#6e6e73;">(residual of {{ $this->money($item->line_total_minor) }})</span>@endif</span>
                                    <span style="display:flex; gap:6px;">
                                        <button wire:click="$set('itemGuests.{{ $item->id }}', 1)" class="pos-btn small {{ ($itemGuests[$item->id] ?? 1) === 1 ? 'active' : '' }}">Guest 1</button>
                                        <button wire:click="$set('itemGuests.{{ $item->id }}', 2)" class="pos-btn small {{ ($itemGuests[$item->id] ?? 1) === 2 ? 'active' : '' }}">Guest 2</button>
                                    </span>
                                </div>
                            @endforeach
                            <button wire:click="splitByItems" class="pos-btn" style="width:100%; margin-top:8px;">Split by items</button>
                        </div>
                    @endif
                @endif
            </div>
            @else
            <div class="pos-section" data-testid="billing-restricted">
                <p style="color:#6e6e73; font-size:14px;">Billing and payment are handled by a cashier. Fire the order to the kitchen, then hand the table over for billing.</p>
            </div>
            @endif

            @if ($invoice)
                <div class="pos-section" data-testid="payment-panel">
                    <h3 class="pos-h3">Invoice #{{ $invoice->invoice_no }}</h3>
                    @foreach ($invoice->lines as $line)
                        <div style="display:flex; justify-content:space-between; font-size:14px; padding:4px 0;">
                            <span>{{ $line->description_snapshot }} × {{ $line->qty }}@foreach ($line->modifiers_snapshot ?? [] as $modifier)<br><span style="color:#6e6e73; font-size:13px;">+ {{ $modifier['name_bn'] ?? $modifier['name_en'] }} · {{ $this->money($modifier['price_delta_minor']) }}</span>@endforeach</span><span>{{ $this->money($line->line_total_minor) }}</span>
                        </div>
                    @endforeach
                    <div style="font-size:14px; margin-top:8px;">
                        <div style="display:flex; justify-content:space-between;"><span>Subtotal</span><span>{{ $this->money($invoice->subtotal_minor) }}</span></div>
                        @if ($invoice->discount_minor > 0)<div style="display:flex; justify-content:space-between;"><span>Discount</span><span>−{{ $this->money($invoice->discount_minor) }}</span></div>@endif
                        @if ($invoice->service_charge_minor > 0)<div style="display:flex; justify-content:space-between;"><span>Service charge</span><span>{{ $this->money($invoice->service_charge_minor) }}</span></div>@endif
                        <div style="display:flex; justify-content:space-between;"><span>VAT</span><span>{{ $this->money($invoice->vat_minor) }}</span></div>
                        <div style="display:flex; justify-content:space-between; font-weight:600; font-size:16px;"><span>Total</span><span>{{ $this->money($invoice->total_minor) }}</span></div>
                        <div style="display:flex; justify-content:space-between;"><span>Balance</span><span>{{ $this->money($invoice->balance_minor_cache) }}</span></div>
                    </div>

                    @if ($invoice->balance_minor_cache > 0 && $canCharge)
                        <div class="pos-paymethods">
                            @foreach (['cash' => 'Cash', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'card' => 'Card'] as $method => $label)
                                <button wire:click="$set('payMethod', '{{ $method }}')" class="pos-btn {{ $payMethod === $method ? 'active' : '' }}">{{ $label }}</button>
                            @endforeach
                        </div>
                        @if ($payMethod === 'cash')
                            <input wire:model="tendered" inputmode="decimal" placeholder="Tendered amount" class="pos-input" style="margin-top:10px;">
                        @endif
                        <button wire:click="pay" class="pos-btn primary" style="margin-top:10px;">Take payment</button>
                    @endif
                    <a href="{{ route('print.receipt', $invoice) }}" target="_blank" style="display:block; text-align:center; margin-top:10px; color:#0071e3; font-size:14px;">Print receipt</a>
                </div>
            @endif

            @if ($session && $canViewBilling && $tableInvoices->isNotEmpty())
                <div class="pos-section" data-testid="table-invoices">
                    <h3 class="pos-h3">Outstanding on this table</h3>
                    @foreach ($tableInvoices as $tableInvoice)
                        <div class="pos-row">
                            <span style="font-size:14px;">Invoice #{{ $tableInvoice->invoice_no }} · {{ $this->money($tableInvoice->total_minor) }} · {{ $this->money($tableInvoice->balance_minor_cache) }} due</span>
                            @if ($invoice && $invoice->id === $tableInvoice->id)
                                <span style="font-size:13px; color:#6e6e73;">Selected</span>
                            @else
                                <button wire:click="selectInvoice({{ $tableInvoice->id }})" class="pos-btn small" style="border-color:#0071e3; color:#0071e3;">Open &amp; pay</button>
                            @endif
                        </div>
                    @endforeach
                    <div style="display:flex; justify-content:space-between; font-weight:600; font-size:14px; margin-top:8px;">
                        <span>Total outstanding</span><span>{{ $this->money($tableInvoices->sum('balance_minor_cache')) }}</span>
                    </div>
                </div>
            @endif

            @if ($session)
                <div class="pos-section">
                    <button wire:click="closeTable" class="pos-btn" style="width:100%;">Close table</button>
                    @if ($canOverride)
                        <input wire:model="overrideReason" placeholder="Override reason (manager)" class="pos-input" style="margin-top:10px;">
                        <button wire:click="overrideClose" class="pos-btn danger" style="margin-top:8px;">Manager override close</button>
                    @endif
                </div>
            @endif
        </div>
    </div>

    <div class="pos-lower">
        @if ($canViewBilling)
        <div class="pos-card">
            <h2 class="pos-h2">Open invoices</h2>
            @forelse ($openInvoices as $open)
                <div class="pos-row">
                    <span style="font-size:14px;">Invoice #{{ $open->invoice_no }} · {{ $this->money($open->balance_minor_cache) }} due</span>
                    <button wire:click="selectInvoice({{ $open->id }})" class="pos-btn small" style="border-color:#0071e3; color:#0071e3;">Open & pay</button>
                </div>
            @empty
                <p style="color:#6e6e73; font-size:14px; padding:10px 0;">No open invoices.</p>
            @endforelse

            <h2 class="pos-h2" style="margin-top:20px;">Recent paid receipts</h2>
            @forelse ($recentPaid as $paid)
                <div class="pos-row">
                    <span style="font-size:14px;">Invoice #{{ $paid->invoice_no }} · {{ $this->money($paid->total_minor) }}</span>
                    <a href="{{ route('print.receipt', $paid) }}" target="_blank" style="color:#0071e3; font-size:13px;">Reprint</a>
                </div>
            @empty
                <p style="color:#6e6e73; font-size:14px; padding:10px 0;">No paid invoices yet today.</p>
            @endforelse
        </div>
        @endif

        @if ($showCash)
            <div data-testid="cash-panel">@livewire('pos.cash-panel')</div>
        @endif
    </div>
</div>
