<div>
    <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:16px;">
        <div>
            <h1 style="font-size:28px; font-weight:700; letter-spacing:-0.02em;">Point of Sale</h1>
            <p style="color:#6e6e73; font-size:14px;">Dine-in and takeaway ordering, billing and payment.</p>
        </div>
        <div style="display:flex; gap:8px;">
            <button wire:click="setMode('dine_in')" style="padding:10px 18px; border-radius:999px; border:1px solid #d2d2d7; background:{{ $mode === 'dine_in' ? '#0071e3' : '#fff' }}; color:{{ $mode === 'dine_in' ? '#fff' : '#1d1d1f' }}; font-size:15px; cursor:pointer;">Dine-in</button>
            <button wire:click="setMode('takeaway')" style="padding:10px 18px; border-radius:999px; border:1px solid #d2d2d7; background:{{ $mode === 'takeaway' ? '#0071e3' : '#fff' }}; color:{{ $mode === 'takeaway' ? '#fff' : '#1d1d1f' }}; font-size:15px; cursor:pointer;">Takeaway</button>
        </div>
    </div>

    @if ($message)
        <div style="background:#f5f5f7; border:1px solid #d2d2d7; border-radius:12px; padding:12px 16px; margin-bottom:16px; font-size:15px;">{{ $message }}</div>
    @endif

    <div style="display:grid; grid-template-columns: 1fr 380px; gap:20px; align-items:start;">
        <div>
            @if ($mode === 'dine_in')
                <h2 style="font-size:17px; font-weight:600; margin-bottom:10px;">Tables</h2>
                <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap:10px; margin-bottom:24px;">
                    @foreach ($tables as $table)
                        <button wire:click="selectTable({{ $table->id }})" style="padding:16px 10px; border-radius:14px; border:1px solid {{ $tableId === $table->id ? '#0071e3' : '#d2d2d7' }}; background:{{ $tableId === $table->id ? '#e8f2fd' : '#fff' }}; cursor:pointer; text-align:center;">
                            <div style="font-size:17px; font-weight:600;">{{ $table->name }}</div>
                            <div style="font-size:12px; color:#6e6e73;">{{ $table->status_cache === 'occupied' ? 'Occupied' : 'Free' }}</div>
                        </button>
                    @endforeach
                </div>
            @endif

            <h2 style="font-size:17px; font-weight:600; margin-bottom:10px;">Menu</h2>
            @foreach ($menu as $category)
                <h3 style="font-size:14px; font-weight:600; color:#6e6e73; margin:16px 0 8px;">{{ $category->name_bn }} · {{ $category->name_en }}</h3>
                <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap:10px;">
                    @foreach ($category->products as $product)
                        <button wire:click="addProduct({{ $product->id }})" style="padding:14px; border-radius:14px; border:1px solid #d2d2d7; background:#fff; cursor:pointer; text-align:left;">
                            <div style="font-size:16px; font-weight:600;">{{ $product->name_bn }}</div>
                            <div style="font-size:13px; color:#6e6e73;">{{ $product->name_en }}</div>
                            <div style="font-size:15px; margin-top:6px;">{{ $this->money($product->priceForBranch(app(\App\Modules\Tenancy\TenantContext::class)->branch())) }}</div>
                        </button>
                    @endforeach
                </div>
            @endforeach

            @if ($pickerProduct)
                <div style="margin-top:24px; background:#fff; border:1px solid #d2d2d7; border-radius:16px; padding:20px;">
                    <h3 style="font-size:17px; font-weight:600;">{{ $pickerProduct->name_bn }} — choose options</h3>
                    @foreach ($pickerGroups as $group)
                        <div style="margin-top:14px;">
                            <div style="font-size:14px; font-weight:600;">{{ $group->name_bn }} · {{ $group->name_en }}
                                <span style="color:#6e6e73; font-weight:400;">({{ $group->is_required ? 'required' : 'optional' }}, {{ $group->min_select }}–{{ $group->max_select }})</span>
                            </div>
                            <div style="display:flex; flex-wrap:wrap; gap:8px; margin-top:8px;">
                                @foreach ($group->modifiers as $modifier)
                                    @php $selected = in_array($modifier->id, $pickerSelection[$group->id] ?? [], true); @endphp
                                    <button wire:click="toggleModifier({{ $group->id }}, {{ $modifier->id }})" style="padding:10px 14px; border-radius:999px; border:1px solid {{ $selected ? '#0071e3' : '#d2d2d7' }}; background:{{ $selected ? '#0071e3' : '#fff' }}; color:{{ $selected ? '#fff' : '#1d1d1f' }}; cursor:pointer; font-size:14px;">
                                        {{ $modifier->name_bn }}@if ($modifier->price_delta_minor > 0) +{{ $this->money($modifier->price_delta_minor) }}@endif
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                    @if ($pickerError)
                        <div style="color:#d70015; font-size:14px; margin-top:12px;">{{ $pickerError }}</div>
                    @endif
                    <div style="display:flex; gap:10px; margin-top:18px;">
                        <button wire:click="confirmPicker" style="padding:12px 22px; border-radius:999px; border:none; background:#0071e3; color:#fff; font-size:15px; cursor:pointer;">{{ $pickerLineIndex !== null ? 'Save options' : 'Add to order' }}</button>
                        <button wire:click="cancelPicker" style="padding:12px 22px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; font-size:15px; cursor:pointer;">Cancel</button>
                    </div>
                </div>
            @endif
        </div>

        <div style="background:#fff; border:1px solid #d2d2d7; border-radius:16px; padding:20px;">
            <h2 style="font-size:17px; font-weight:600;">Current order</h2>
            @if ($session)
                <div style="font-size:13px; color:#6e6e73; margin-top:4px;">Table session #{{ $session->id }} · {{ $session->status }}</div>
            @elseif ($mode === 'takeaway')
                <div style="font-size:13px; color:#6e6e73; margin-top:4px;">Takeaway order</div>
            @endif

            @forelse ($cartLines as $line)
                <div style="display:flex; justify-content:space-between; align-items:center; padding:10px 0; border-bottom:1px solid #f0f0f2;">
                    <div>
                        <div style="font-size:15px; font-weight:500;">{{ $line['product']->name_bn }}</div>
                        @foreach ($line['modifiers'] as $modifier)
                            <div style="font-size:12px; color:#6e6e73;">+ {{ $modifier->name_bn }}</div>
                        @endforeach
                        <div style="font-size:12px; color:#6e6e73;">{{ $this->money($line['total']) }}</div>
                    </div>
                    <div style="display:flex; align-items:center; gap:6px;">
                        <button wire:click="changeQty({{ $line['index'] }}, -1)" style="width:32px; height:32px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; cursor:pointer;">−</button>
                        <span style="min-width:20px; text-align:center;">{{ $line['qty'] }}</span>
                        <button wire:click="changeQty({{ $line['index'] }}, 1)" style="width:32px; height:32px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; cursor:pointer;">+</button>
                        <button wire:click="editLine({{ $line['index'] }})" style="padding:6px 10px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; cursor:pointer; font-size:12px;">Options</button>
                        <button wire:click="removeLine({{ $line['index'] }})" style="padding:6px 10px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; cursor:pointer; font-size:12px;">Remove</button>
                    </div>
                </div>
            @empty
                <p style="color:#6e6e73; font-size:14px; padding:12px 0;">No items yet. Tap a menu item to add it.</p>
            @endforelse

            <div style="display:flex; justify-content:space-between; font-size:16px; font-weight:600; margin-top:14px;">
                <span>Total</span><span>{{ $this->money($cartTotal) }}</span>
            </div>

            <button wire:click="placeOrder" @disabled(empty($cartLines)) style="width:100%; margin-top:14px; padding:14px; border-radius:999px; border:none; background:#0071e3; color:#fff; font-size:16px; cursor:pointer; opacity:{{ empty($cartLines) ? '0.4' : '1' }};">Fire to kitchen</button>

            <div style="margin-top:20px; border-top:1px solid #f0f0f2; padding-top:16px;">
                <h3 style="font-size:15px; font-weight:600;">Billing</h3>
                <label style="display:block; font-size:13px; color:#6e6e73; margin-top:10px;">Discount %</label>
                <input wire:model="discountPercent" inputmode="decimal" placeholder="0" style="width:100%; padding:10px 12px; border:1px solid #d2d2d7; border-radius:10px; font-size:15px;">
                <button wire:click="bill" style="width:100%; margin-top:10px; padding:12px; border-radius:999px; border:1px solid #0071e3; background:#fff; color:#0071e3; font-size:15px; cursor:pointer;">Issue invoice</button>

                @if ($mode === 'dine_in' && $session)
                    <div style="display:flex; gap:8px; margin-top:10px;">
                        <input wire:model="splitCount" type="number" min="2" max="10" style="width:70px; padding:10px; border:1px solid #d2d2d7; border-radius:10px;">
                        <button wire:click="splitEvenly" style="flex:1; padding:12px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; font-size:14px; cursor:pointer;">Split evenly</button>
                    </div>
                    @if ($sessionItems->isNotEmpty())
                        <div style="margin-top:12px;">
                            <div style="font-size:13px; color:#6e6e73;">Split by items — assign each item to Guest 1 or 2:</div>
                            @foreach ($sessionItems as $item)
                                <div style="display:flex; justify-content:space-between; align-items:center; padding:6px 0;">
                                    <span style="font-size:14px;">{{ $item->product_name_bn }} × {{ $item->qty }}</span>
                                    <span>
                                        <button wire:click="$set('itemGuests.{{ $item->id }}', 1)" style="padding:6px 12px; border-radius:999px; border:1px solid #d2d2d7; background:{{ ($itemGuests[$item->id] ?? 1) === 1 ? '#0071e3' : '#fff' }}; color:{{ ($itemGuests[$item->id] ?? 1) === 1 ? '#fff' : '#1d1d1f' }}; cursor:pointer;">Guest 1</button>
                                        <button wire:click="$set('itemGuests.{{ $item->id }}', 2)" style="padding:6px 12px; border-radius:999px; border:1px solid #d2d2d7; background:{{ ($itemGuests[$item->id] ?? 1) === 2 ? '#0071e3' : '#fff' }}; color:{{ ($itemGuests[$item->id] ?? 1) === 2 ? '#fff' : '#1d1d1f' }}; cursor:pointer;">Guest 2</button>
                                    </span>
                                </div>
                            @endforeach
                            <button wire:click="splitByItems" style="width:100%; margin-top:8px; padding:12px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; font-size:14px; cursor:pointer;">Split by items</button>
                        </div>
                    @endif
                @endif
            </div>

            @if ($invoice)
                <div style="margin-top:20px; border-top:1px solid #f0f0f2; padding-top:16px;">
                    <h3 style="font-size:15px; font-weight:600;">Invoice #{{ $invoice->invoice_no }}</h3>
                    @foreach ($invoice->lines as $line)
                        <div style="display:flex; justify-content:space-between; font-size:14px; padding:4px 0;">
                            <span>{{ $line->description }} × {{ $line->qty }}</span><span>{{ $this->money($line->line_total_minor) }}</span>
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

                    @if ($invoice->balance_minor_cache > 0)
                        <div style="display:flex; gap:8px; margin-top:14px;">
                            @foreach (['cash' => 'Cash', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'card' => 'Card'] as $method => $label)
                                <button wire:click="$set('payMethod', '{{ $method }}')" style="flex:1; padding:10px; border-radius:999px; border:1px solid {{ $payMethod === $method ? '#0071e3' : '#d2d2d7' }}; background:{{ $payMethod === $method ? '#0071e3' : '#fff' }}; color:{{ $payMethod === $method ? '#fff' : '#1d1d1f' }}; cursor:pointer; font-size:14px;">{{ $label }}</button>
                            @endforeach
                        </div>
                        @if ($payMethod === 'cash')
                            <input wire:model="tendered" inputmode="decimal" placeholder="Tendered amount" style="width:100%; margin-top:10px; padding:10px 12px; border:1px solid #d2d2d7; border-radius:10px; font-size:15px;">
                        @endif
                        <button wire:click="pay" style="width:100%; margin-top:10px; padding:14px; border-radius:999px; border:none; background:#0071e3; color:#fff; font-size:16px; cursor:pointer;">Take payment</button>
                    @endif
                    <a href="{{ route('print.receipt', $invoice) }}" target="_blank" style="display:block; text-align:center; margin-top:10px; color:#0071e3; font-size:14px;">Print receipt</a>
                </div>
            @endif

            @if ($session)
                <div style="margin-top:20px; border-top:1px solid #f0f0f2; padding-top:16px;">
                    <button wire:click="closeTable" style="width:100%; padding:12px; border-radius:999px; border:1px solid #d2d2d7; background:#fff; font-size:14px; cursor:pointer;">Close table</button>
                    @if ($canOverride)
                        <input wire:model="overrideReason" placeholder="Override reason (manager)" style="width:100%; margin-top:10px; padding:10px 12px; border:1px solid #d2d2d7; border-radius:10px; font-size:14px;">
                        <button wire:click="overrideClose" style="width:100%; margin-top:8px; padding:12px; border-radius:999px; border:1px solid #d70015; background:#fff; color:#d70015; font-size:14px; cursor:pointer;">Manager override close</button>
                    @endif
                </div>
            @endif
        </div>
    </div>

    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:20px; margin-top:24px; align-items:start;">
        <div style="background:#fff; border:1px solid #d2d2d7; border-radius:16px; padding:20px;">
            <h2 style="font-size:17px; font-weight:600;">Open invoices</h2>
            @forelse ($openInvoices as $open)
                <div style="display:flex; justify-content:space-between; align-items:center; padding:10px 0; border-bottom:1px solid #f0f0f2;">
                    <span style="font-size:14px;">Invoice #{{ $open->invoice_no }} · {{ $this->money($open->balance_minor_cache) }} due</span>
                    <button wire:click="selectInvoice({{ $open->id }})" style="padding:8px 16px; border-radius:999px; border:1px solid #0071e3; background:#fff; color:#0071e3; cursor:pointer; font-size:13px;">Open & pay</button>
                </div>
            @empty
                <p style="color:#6e6e73; font-size:14px; padding:10px 0;">No open invoices.</p>
            @endforelse

            <h2 style="font-size:17px; font-weight:600; margin-top:20px;">Recent paid receipts</h2>
            @forelse ($recentPaid as $paid)
                <div style="display:flex; justify-content:space-between; align-items:center; padding:10px 0; border-bottom:1px solid #f0f0f2;">
                    <span style="font-size:14px;">Invoice #{{ $paid->invoice_no }} · {{ $this->money($paid->total_minor) }}</span>
                    <a href="{{ route('print.receipt', $paid) }}" target="_blank" style="color:#0071e3; font-size:13px;">Reprint</a>
                </div>
            @empty
                <p style="color:#6e6e73; font-size:14px; padding:10px 0;">No paid invoices yet today.</p>
            @endforelse
        </div>

        @livewire('pos.cash-panel')
    </div>
</div>
