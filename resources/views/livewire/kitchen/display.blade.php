<div wire:poll.5s="checkNewTickets"
     x-data="{
        soundOn: @entangle('soundOn'),
        beep() {
            if (!this.soundOn) return;
            try {
                const ctx = new (window.AudioContext || window.webkitAudioContext)();
                const osc = ctx.createOscillator(); const gain = ctx.createGain();
                osc.frequency.value = 880; osc.connect(gain); gain.connect(ctx.destination);
                gain.gain.value = 0.15; osc.start(); osc.stop(ctx.currentTime + 0.25);
            } catch (e) {}
        },
        now: Date.now(),
        elapsed(firedAt) {
            const s = Math.max(0, Math.floor((this.now - firedAt) / 1000));
            return String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
        },
        level(firedAt) {
            const m = (this.now - firedAt) / 60000;
            return m >= {{ $redMinutes }} ? 'red' : (m >= {{ $amberMinutes }} ? 'amber' : 'ok');
        }
     }"
     x-init="setInterval(() => now = Date.now(), 1000); window.dinevaraRealtime?.('{{ $realtimeChannel }}', ['order.placed', 'ticket.updated', 'service.request'], () => { $wire.$refresh(); beep(); }, $el.querySelector('[data-connection-badge]'))"
     x-on:livewire:update.window="if ($wire.lastTicketId > (window.__kdsLast ?? 0)) { beep(); } window.__kdsLast = $wire.lastTicketId">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap;">
        <div>
            <h1 style="font-size:28px; font-weight:700; letter-spacing:-.02em; margin:0 0 4px;">Kitchen</h1>
            <p style="color:#6e6e73; margin:0;">{{ $openCount }} open ticket(s) · amber at {{ $amberMinutes }}m · red at {{ $redMinutes }}m · <span data-connection-badge>Polling live</span></p>
        </div>
        <button type="button" wire:click="toggleSound" style="border:1px solid #d2d2d7; background:#fff; border-radius:999px; padding:8px 16px; cursor:pointer;">
            Sound: {{ $soundOn ? 'On' : 'Off' }}
        </button>
    </div>

    @if ($error)
        <div role="alert" style="margin-top:14px; background:#fdf0ef; border:1px solid #f3c2bd; color:#7a1f16; border-radius:12px; padding:10px 14px; font-weight:600;">{{ $error }}</div>
    @endif

    @if ($notice)
        <div style="margin-top:14px; background:#eaf7ee; border:1px solid #bfe6cc; border-radius:12px; padding:10px 14px;">{{ $notice }}</div>
    @endif

    <nav style="display:flex; gap:8px; flex-wrap:wrap; margin:18px 0 4px;" aria-label="Station boards">
        @foreach (['all' => 'All stations', 'kitchen' => 'Kitchen', 'grill' => 'Grill', 'bar' => 'Drinks bar', 'expo' => 'Expo'] as $key => $label)
            <button type="button" wire:click="setBoard('{{ $key }}')"
                style="border-radius:999px; padding:9px 18px; cursor:pointer; border:1px solid {{ $board === $key ? '#14532d' : '#d2d2d7' }}; background:{{ $board === $key ? '#14532d' : '#fff' }}; color:{{ $board === $key ? '#fff' : '#1d1d1f' }}; font-weight:600;">
                {{ $label }}
            </button>
        @endforeach
    </nav>

    @if ($board === 'expo')
        <h2 style="font-size:19px; font-weight:700; margin:22px 0 12px;">Expo — table readiness</h2>
        <div style="display:grid; grid-template-columns:repeat(auto-fill,minmax(300px,1fr)); gap:16px;">
            @forelse ($expo as $group)
                <div style="background:#fff; border:1px solid {{ $group['allReady'] ? '#14532d' : '#e5e5ea' }}; border-radius:16px; padding:18px;">
                    <div style="display:flex; justify-content:space-between; align-items:baseline;">
                        <strong style="font-size:18px;">{{ $group['table'] }}</strong>
                        <span style="color:#6e6e73; font-size:13px;">{{ $group['served'] }}/{{ $group['total'] }} served · {{ $group['ready'] }} ready</span>
                    </div>
                    @if ($group['allReady'])
                        <div style="margin-top:10px; background:#eaf7ee; border-radius:10px; padding:8px 12px; font-weight:600; color:#14532d;">Ready to serve</div>
                    @endif
                    <div style="margin-top:12px; display:grid; gap:10px;">
                        @foreach ($group['tickets'] as $ticket)
                            <div>
                                <div style="display:flex; justify-content:space-between; align-items:center;">
                                    <span style="font-weight:600; text-transform:capitalize;">{{ $ticket->station }} · #{{ $ticket->order_id }}</span>
                                    <span x-text="elapsed({{ $ticket->fired_at?->getTimestampMs() ?? 0 }})" style="font-variant-numeric:tabular-nums; color:#6e6e73;"></span>
                                </div>
                                @foreach ($ticket->items as $item)
                                    <div style="display:flex; justify-content:space-between; padding:4px 0; font-size:15px;">
                                        <span>{{ $item->qty }} × {{ $item->orderItem->name_snapshot_bn }}</span>
                                        <span style="color:#6e6e73;">{{ $item->status }}</span>
                                    </div>
                                @endforeach
                                @if ($ticket->items->contains('status', 'ready'))
                                    <button type="button" wire:click="serveTicket({{ $ticket->id }})" style="margin-top:8px; width:100%; background:#14532d; color:#fff; border:0; border-radius:10px; padding:10px; font-weight:600; cursor:pointer;">Serve all ready</button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @empty
                <div style="background:#fff; border:1px solid #e5e5ea; border-radius:16px; padding:32px; text-align:center; color:#6e6e73;">No open tickets. The kitchen is clear.</div>
            @endforelse
        </div>
    @else
        @forelse ($ticketsByStation as $station => $tickets)
            @if ($board === 'all' || $board === $station)
                <h2 style="font-size:17px; font-weight:600; margin:28px 0 12px; text-transform:capitalize;">{{ $station }} ({{ $tickets->count() }})</h2>
                <div style="display:grid; grid-template-columns:repeat(auto-fill,minmax(300px,1fr)); gap:16px;">
                    @foreach ($tickets as $ticket)
                        <div x-data="{ firedAt: {{ $ticket->fired_at?->getTimestampMs() ?? 0 }} }"
                             :style="'background:#fff; border-radius:16px; padding:18px; border:2px solid ' + (level(firedAt) === 'red' ? '#d70015' : (level(firedAt) === 'amber' ? '#e6a100' : '#e5e5ea'))">
                            <div style="display:flex; justify-content:space-between; align-items:baseline; gap:8px;">
                                <strong>Order #{{ $ticket->order_id }}</strong>
                                <span style="font-variant-numeric:tabular-nums; font-weight:700;" x-text="elapsed(firedAt)"></span>
                            </div>
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:2px;">
                                <span style="color:#6e6e73; font-size:13px;">{{ $ticket->tableSession?->table?->name ?? 'Takeaway' }} · {{ $ticket->order?->channel === 'qr' ? 'QR' : 'POS' }}</span>
                                <span x-show="level(firedAt) !== 'ok'" x-text="level(firedAt) === 'red' ? 'LATE' : 'Waiting'" style="font-size:12px; font-weight:700; color:#d70015;"></span>
                            </div>
                            @if ($ticket->priority > 0)
                                <div style="margin-top:6px; font-size:12px; font-weight:700; color:#b25000;">RUSH ×{{ $ticket->priority }}</div>
                            @endif
                            <div style="margin-top:12px; display:grid; gap:8px;">
                                @foreach ($ticket->items as $item)
                                    <div style="display:flex; gap:8px;">
                                        <button type="button" wire:click="advance({{ $item->id }})"
                                            style="flex:1; text-align:left; border:1px solid #e5e5ea; border-radius:12px; padding:12px 14px; min-height:48px; background:{{ $item->status === 'ready' ? '#eaf7ee' : ($item->status === 'preparing' ? '#fff4e0' : '#f5f5f7') }}; cursor:pointer; font-size:15px;">
                                            {{ $item->qty }} × {{ $item->orderItem->name_snapshot_bn }}
                                            <span style="float:right; color:#6e6e73; font-size:13px;">{{ $item->status }}</span>
                                            @foreach ($item->orderItem->modifiers as $modifier)
                                                <div style="color:#b25000; font-size:14px; font-weight:600; margin-top:4px;">+ {{ $modifier->displayName() }}</div>
                                            @endforeach
                                            @if ($item->orderItem->note)
                                                <div style="color:#6e6e73; font-size:13px; margin-top:4px;">{{ $item->orderItem->note }}</div>
                                            @endif
                                        </button>
                                        <button type="button" wire:click="eightySix({{ $item->orderItem->product_id }})" wire:confirm="86 {{ $item->orderItem->name_snapshot_en }} at this branch?"
                                            title="86 this item" style="border:1px solid #f0c9c9; background:#fff5f5; color:#d70015; border-radius:12px; padding:0 12px; font-weight:700; cursor:pointer;">86</button>
                                    </div>
                                @endforeach
                            </div>
                            <button type="button" wire:click="bump({{ $ticket->id }})" style="margin-top:10px; border:1px solid #d2d2d7; background:#fff; border-radius:10px; padding:8px 14px; cursor:pointer; font-weight:600;">Rush ↑</button>
                        </div>
                    @endforeach
                </div>
            @endif
        @empty
            <div style="background:#fff; border:1px solid #e5e5ea; border-radius:16px; padding:32px; text-align:center; color:#6e6e73; margin-top:20px;">
                No open tickets. The kitchen is clear.
            </div>
        @endforelse
    @endif

    @if ($eightySixed->isNotEmpty())
        <section style="margin-top:28px;">
            <h2 style="font-size:17px; font-weight:600; margin:0 0 12px;">86'd at this branch</h2>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                @foreach ($eightySixed as $branchProduct)
                    <span style="display:inline-flex; align-items:center; gap:8px; background:#fff5f5; border:1px solid #f0c9c9; border-radius:999px; padding:6px 8px 6px 14px;">
                        {{ $branchProduct->product->name_bn }}
                        <button type="button" wire:click="restore({{ $branchProduct->product_id }})" style="background:#14532d; color:#fff; border:0; border-radius:999px; padding:4px 12px; cursor:pointer; font-weight:600;">Restore</button>
                    </span>
                @endforeach
            </div>
        </section>
    @endif
</div>
