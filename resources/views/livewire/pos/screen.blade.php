<div>
    <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:20px;">
        <div>
            <h1 style="font-size:28px; font-weight:700; letter-spacing:-.02em; margin:0;">Point of sale</h1>
            <p style="color:#6e6e73; margin:4px 0 0;">Pick a table, add items, fire to the kitchen.</p>
        </div>
        @if (! $registerOpen)
            <button wire:click="openRegister" style="background:#0071e3; color:#fff; border:0; border-radius:980px; padding:10px 20px; font-size:15px; cursor:pointer;">Open cash register</button>
        @else
            <span style="color:#248a3d; font-size:14px;">● Register open</span>
        @endif
    </div>

    @if ($message)
        <div style="background:#eaf7ee; border:1px solid #b7e4c7; color:#14532d; border-radius:12px; padding:12px 16px; margin-bottom:20px;">{{ $message }}</div>
    @endif

    <div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:24px;">
        @foreach ($tables as $table)
            <button wire:click="selectTable({{ $table->id }})"
                style="min-width:92px; padding:14px 16px; border-radius:14px; cursor:pointer; font-size:16px;
                border:1px solid {{ $tableId === $table->id ? '#0071e3' : '#e5e5ea' }};
                background:{{ $tableId === $table->id ? '#e8f2fd' : ($table->status_cache === 'occupied' ? '#fff4e0' : '#fff') }};">
                {{ $table->name }}
                <div style="font-size:12px; color:#6e6e73;">{{ $table->status_cache }}</div>
            </button>
        @endforeach
    </div>

    @if ($sessionId)
        <div style="display:grid; grid-template-columns:2fr 1fr; gap:24px; align-items:start;">
            <div>
                @foreach ($menu as $category)
                    <h2 style="font-size:17px; font-weight:600; margin:20px 0 10px;">{{ $category->name_bn }} <span style="color:#6e6e73; font-weight:400;">{{ $category->name_en }}</span></h2>
                    <div style="display:grid; grid-template-columns:repeat(auto-fill,minmax(180px,1fr)); gap:10px;">
                        @foreach ($category->products as $product)
                            <button wire:click="addProduct({{ $product->id }})"
                                style="text-align:left; background:#fff; border:1px solid #e5e5ea; border-radius:14px; padding:14px; cursor:pointer; min-height:84px;">
                                <div style="font-size:16px; font-weight:600;">{{ $product->name_bn }}</div>
                                <div style="color:#6e6e73; font-size:13px;">{{ $product->name_en }}</div>
                                <div style="margin-top:6px; font-size:15px;">{{ $this->money($product->priceForBranch(app(\App\Modules\Tenancy\TenantContext::class)->branch())) }}</div>
                            </button>
                        @endforeach
                    </div>
                @endforeach
            </div>

            <div style="background:#fff; border:1px solid #e5e5ea; border-radius:18px; padding:20px; position:sticky; top:20px;">
                <h2 style="font-size:17px; font-weight:600; margin:0 0 14px;">Current order</h2>
                @forelse ($cartLines as $line)
                    <div style="display:flex; justify-content:space-between; align-items:center; padding:8px 0; border-bottom:1px solid #f0f0f2;">
                        <div>
                            <div style="font-size:15px;">{{ $line['product']->name_bn }}</div>
                            <div style="color:#6e6e73; font-size:13px;">{{ $this->money($line['total']) }}</div>
                        </div>
                        <div style="display:flex; gap:6px; align-items:center;">
                            <button wire:click="changeQty({{ $line['index'] }}, -1)" style="width:34px; height:34px; border-radius:50%; border:1px solid #e5e5ea; background:#f5f5f7; cursor:pointer;">−</button>
                            <span style="min-width:20px; text-align:center;">{{ $line['qty'] }}</span>
                            <button wire:click="changeQty({{ $line['index'] }}, 1)" style="width:34px; height:34px; border-radius:50%; border:1px solid #e5e5ea; background:#f5f5f7; cursor:pointer;">+</button>
                        </div>
                    </div>
                @empty
                    <p style="color:#6e6e73;">Tap menu items to add them.</p>
                @endforelse

                <div style="display:flex; justify-content:space-between; margin-top:16px; font-size:17px; font-weight:600;">
                    <span>Subtotal</span><span>{{ $this->money($cartTotal) }}</span>
                </div>

                <button wire:click="placeOrder" @disabled(empty($cartLines))
                    style="width:100%; margin-top:16px; background:#0071e3; color:#fff; border:0; border-radius:12px; padding:14px; font-size:16px; cursor:pointer; opacity:{{ empty($cartLines) ? .4 : 1 }};">
                    Fire order to kitchen
                </button>

                @if ($lastOrderId && ! $invoice)
                    <button wire:click="bill" style="width:100%; margin-top:10px; background:#f5f5f7; color:#1d1d1f; border:1px solid #e5e5ea; border-radius:12px; padding:14px; font-size:16px; cursor:pointer;">
                        Request bill
                    </button>
                @endif

                @if ($invoice)
                    <div style="margin-top:20px; border-top:1px solid #f0f0f2; padding-top:16px;">
                        <h3 style="font-size:15px; font-weight:600; margin:0 0 10px;">Invoice #{{ $invoice->invoice_no }}</h3>
                        @foreach ($invoice->lines as $line)
                            <div style="display:flex; justify-content:space-between; font-size:14px; padding:3px 0;">
                                <span>{{ $line->qty }} × {{ $line->description_snapshot }}</span>
                                <span>{{ $this->money($line->line_total_minor) }}</span>
                            </div>
                        @endforeach
                        <div style="font-size:14px; color:#6e6e73; margin-top:8px;">
                            <div style="display:flex; justify-content:space-between;"><span>Discount</span><span>−{{ $this->money($invoice->discount_minor) }}</span></div>
                            <div style="display:flex; justify-content:space-between;"><span>Service charge</span><span>{{ $this->money($invoice->service_charge_minor) }}</span></div>
                            <div style="display:flex; justify-content:space-between;"><span>VAT</span><span>{{ $this->money($invoice->vat_minor) }}</span></div>
                            <div style="display:flex; justify-content:space-between; color:#1d1d1f; font-weight:600; font-size:16px; margin-top:6px;"><span>Total</span><span>{{ $this->money($invoice->total_minor) }}</span></div>
                        </div>

                        <div style="display:flex; gap:8px; margin-top:14px;">
                            @foreach (['cash' => 'Cash', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'card' => 'Card'] as $method => $label)
                                <button wire:click="$set('payMethod', '{{ $method }}')"
                                    style="flex:1; padding:10px 0; border-radius:10px; cursor:pointer; font-size:14px; border:1px solid {{ $payMethod === $method ? '#0071e3' : '#e5e5ea' }}; background:{{ $payMethod === $method ? '#e8f2fd' : '#fff' }};">{{ $label }}</button>
                            @endforeach
                        </div>
                        @if ($payMethod === 'cash')
                            <input wire:model="tendered" type="number" step="0.01" placeholder="Tendered ৳"
                                style="width:100%; margin-top:10px; padding:12px; border:1px solid #e5e5ea; border-radius:10px; font-size:15px; box-sizing:border-box;">
                        @endif
                        <button wire:click="pay" style="width:100%; margin-top:10px; background:#248a3d; color:#fff; border:0; border-radius:12px; padding:14px; font-size:16px; cursor:pointer;">
                            Take payment & close table
                        </button>
                        <a href="{{ route('print.receipt', $invoice) }}" target="_blank" style="display:block; text-align:center; margin-top:10px; color:#0071e3; text-decoration:none;">Print receipt</a>
                    </div>
                @endif
            </div>
        </div>
    @endif
</div>
