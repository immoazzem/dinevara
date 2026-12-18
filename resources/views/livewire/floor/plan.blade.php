<div wire:poll.5s x-data x-init="window.dinevaraRealtime?.('{{ $realtimeChannel }}', ['order.placed', 'ticket.updated', 'service.request'], () => $wire.$refresh(), $el.querySelector('[data-connection-badge]'))">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap;">
        <div>
            <h1 style="font-size:28px; font-weight:700; letter-spacing:-.02em; margin:0 0 4px;">Floor plan</h1>
            <p style="color:#6e6e73; margin:0;">{{ $branch?->name }} · tap a table to manage its session · <span data-connection-badge>Polling live</span></p>
        </div>
    </div>

    @if ($notice)
        <div style="margin-top:14px; background:#eaf7ee; border:1px solid #bfe6cc; border-radius:12px; padding:10px 14px;">{{ $notice }}</div>
    @endif

    <nav style="display:flex; gap:8px; flex-wrap:wrap; margin:18px 0 4px;" aria-label="Zones">
        <button type="button" wire:click="setZone('all')" style="border-radius:999px; padding:9px 18px; cursor:pointer; border:1px solid {{ $zone === 'all' ? '#14532d' : '#d2d2d7' }}; background:{{ $zone === 'all' ? '#14532d' : '#fff' }}; color:{{ $zone === 'all' ? '#fff' : '#1d1d1f' }}; font-weight:600;">All zones</button>
        @foreach ($zones as $zoneName)
            <button type="button" wire:click="setZone('{{ $zoneName }}')" style="border-radius:999px; padding:9px 18px; cursor:pointer; border:1px solid {{ $zone === $zoneName ? '#14532d' : '#d2d2d7' }}; background:{{ $zone === $zoneName ? '#14532d' : '#fff' }}; color:{{ $zone === $zoneName ? '#fff' : '#1d1d1f' }}; font-weight:600;">{{ $zoneName }}</button>
        @endforeach
    </nav>

    <div style="display:flex; gap:16px; flex-wrap:wrap; margin-top:12px; font-size:13px; color:#6e6e73;">
        <span><span style="display:inline-block; width:12px; height:12px; border-radius:3px; background:#eaf7ee; border:1px solid #14532d;"></span> Free</span>
        <span><span style="display:inline-block; width:12px; height:12px; border-radius:3px; background:#fff4e0; border:1px solid #e6a100;"></span> Occupied</span>
        <span><span style="display:inline-block; width:12px; height:12px; border-radius:3px; background:#ffe9e9; border:1px solid #d70015;"></span> Bill requested</span>
        <span>🔔 Waiter called</span>
    </div>

    <div style="position:relative; margin-top:16px; background:#fff; border:1px solid #e5e5ea; border-radius:20px; min-height:420px; overflow:hidden;">
        @foreach ($tables as $table)
            @if ($zone === 'all' || $zone === $table->zone)
                @php
                    $session = $table->sessions->first();
                    $tableRequests = $session ? ($requestsBySession[$session->id] ?? collect()) : collect();
                    $waiterCalled = $tableRequests->contains('type', 'waiter');
                    $state = ! $session ? 'free' : ($session->status === 'bill_requested' ? 'bill' : ($session->status === 'settling' ? 'settling' : 'occupied'));
                    $bg = ['free' => '#eaf7ee', 'occupied' => '#fff4e0', 'bill' => '#ffe9e9', 'settling' => '#e8f0fe'][$state];
                    $border = ['free' => '#14532d', 'occupied' => '#e6a100', 'bill' => '#d70015', 'settling' => '#0071e3'][$state];
                    $x = $table->pos_x ?? (($loop->index % 4) * 25 + 5);
                    $y = $table->pos_y ?? (intdiv($loop->index, 4) * 30 + 8);
                @endphp
                <button type="button" wire:click="selectTable({{ $table->id }})"
                    style="position:absolute; left:{{ $x }}%; top:{{ $y }}%; width:19%; min-height:84px; border-radius:14px; border:2px solid {{ $border }}; background:{{ $bg }}; cursor:pointer; padding:8px; text-align:center; {{ $selectedTableId === $table->id ? 'outline:3px solid #1d1d1f;' : '' }}">
                    <div style="font-weight:800; font-size:17px;">{{ $table->name }}@if ($waiterCalled) 🔔@endif</div>
                    <div style="font-size:12px; color:#6e6e73;">{{ $table->zone }} · {{ $table->seats }} seats</div>
                    <div style="font-size:12px; font-weight:700; margin-top:2px;">{{ ['free' => 'Free', 'occupied' => 'Occupied', 'bill' => 'Bill requested', 'settling' => 'Settling'][$state] }}</div>
                    @if ($session)
                        <div style="font-size:12px;">{{ $session->guest_count }} guests · {{ $session->orders->count() }} order(s)</div>
                    @endif
                </button>
            @endif
        @endforeach
    </div>

    @if ($selected)
        @php
            $session = $selected->sessions->first();
            $selectedRequests = $session ? ($requestsBySession[$session->id] ?? collect()) : collect();
        @endphp
        <section style="margin-top:18px; background:#fff; border:1px solid #e5e5ea; border-radius:20px; padding:20px;">
            <h2 style="margin:0 0 6px; font-size:20px;">Table {{ $selected->name }} <span style="color:#6e6e73; font-size:14px;">{{ $selected->zone }} · {{ $selected->seats }} seats</span></h2>

            @if (! $session)
                <p style="color:#6e6e73;">This table is free.</p>
                <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <label>Guests <input type="number" wire:model="guestCount" min="1" max="30" style="width:80px; border:1px solid #d2d2d7; border-radius:10px; padding:8px;"></label>
                    <button type="button" wire:click="openSession" style="background:#14532d; color:#fff; border:0; border-radius:999px; padding:10px 20px; font-weight:600; cursor:pointer;">Open table</button>
                </div>
            @else
                <p style="color:#6e6e73;">Session since {{ $session->opened_at?->format('H:i') }} · {{ $session->guest_count }} guests · status {{ $session->status }} · source {{ $session->source }}</p>

                @if ($selectedRequests->isNotEmpty())
                    <div style="margin:12px 0; display:grid; gap:8px;">
                        @foreach ($selectedRequests as $request)
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; background:#fff8e6; border:1px solid #f0d9a0; border-radius:12px; padding:10px 14px;">
                                <span><strong>{{ $request->type === 'waiter' ? '🔔 Waiter called' : '🧾 Bill requested' }}</strong> · {{ $request->created_at->diffForHumans() }} · {{ $request->status }}</span>
                                <span style="display:flex; gap:8px;">
                                    @if ($request->status === 'open')
                                        <button type="button" wire:click="acknowledgeRequest({{ $request->id }})" style="border:1px solid #d2d2d7; background:#fff; border-radius:999px; padding:6px 14px; cursor:pointer; font-weight:600;">Acknowledge</button>
                                    @endif
                                    <button type="button" wire:click="completeRequest({{ $request->id }})" style="background:#14532d; color:#fff; border:0; border-radius:999px; padding:6px 14px; cursor:pointer; font-weight:600;">Done</button>
                                </span>
                            </div>
                        @endforeach
                    </div>
                @endif

                <div style="display:grid; gap:6px; margin:12px 0;">
                    @forelse ($session->orders as $order)
                        <div style="display:flex; justify-content:space-between; font-size:14px; border-bottom:1px solid #f0f0f2; padding:6px 0;">
                            <span>Order #{{ $order->id }} ({{ $order->channel }}) · {{ $order->items->whereNull('voided_at')->count() }} item(s)</span>
                            <span>{{ $order->fulfilment_status }} · ৳{{ number_format($order->subtotalMinor() / 100, 2) }}</span>
                        </div>
                    @empty
                        <p style="color:#6e6e73; font-size:14px;">No orders yet on this session.</p>
                    @endforelse
                </div>

                <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                    <a href="{{ route('staff.pos.screen') }}" style="background:#14532d; color:#fff; border-radius:999px; padding:10px 20px; font-weight:600; text-decoration:none;">Open in POS</a>
                    @if ($session->status === 'open')
                        <button type="button" wire:click="requestBill" style="border:1px solid #d2d2d7; background:#fff; border-radius:999px; padding:10px 20px; font-weight:600; cursor:pointer;">Request bill</button>
                    @endif
                    <button type="button" wire:click="closeSession" style="border:1px solid #d2d2d7; background:#fff; border-radius:999px; padding:10px 20px; font-weight:600; cursor:pointer;">Close table</button>
                    <span style="display:inline-flex; gap:8px; align-items:center;">
                        <select wire:model="transferToId" style="border:1px solid #d2d2d7; border-radius:10px; padding:9px;">
                            <option value="">Transfer to…</option>
                            @foreach ($freeTables as $free)
                                <option value="{{ $free->id }}">{{ $free->name }}</option>
                            @endforeach
                        </select>
                        <button type="button" wire:click="transferSession" style="border:1px solid #d2d2d7; background:#fff; border-radius:999px; padding:10px 20px; font-weight:600; cursor:pointer;">Transfer</button>
                    </span>
                    <span style="display:inline-flex; gap:8px; align-items:center;">
                        <select wire:model="mergeToId" style="border:1px solid #d2d2d7; border-radius:10px; padding:9px;">
                            <option value="">Merge into…</option>
                            @foreach ($occupiedTables as $occupied)
                                <option value="{{ $occupied->id }}">{{ $occupied->name }}</option>
                            @endforeach
                        </select>
                        <button type="button" wire:click="mergeSession" style="border:1px solid #d2d2d7; background:#fff; border-radius:999px; padding:10px 20px; font-weight:600; cursor:pointer;">Merge</button>
                    </span>
                </div>
            @endif
        </section>
    @endif
</div>
