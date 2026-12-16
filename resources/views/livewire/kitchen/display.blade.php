<div>
    <h1 style="font-size:28px; font-weight:700; letter-spacing:-.02em; margin:0 0 4px;">Kitchen</h1>
    <p style="color:#6e6e73; margin:0 0 24px;">Tap an item to move it forward: queued → preparing → ready → served.</p>

    @forelse ($ticketsByStation as $station => $tickets)
        <h2 style="font-size:17px; font-weight:600; margin:28px 0 12px; text-transform:capitalize;">{{ $station }}</h2>
        <div style="display:grid; grid-template-columns:repeat(auto-fill,minmax(280px,1fr)); gap:16px;">
            @foreach ($tickets as $ticket)
                <div style="background:#fff; border:1px solid #e5e5ea; border-radius:16px; padding:18px;">
                    <div style="display:flex; justify-content:space-between; align-items:baseline;">
                        <strong>Order #{{ $ticket->order_id }}</strong>
                        <span style="color:#6e6e73; font-size:13px;">{{ $ticket->tableSession?->table?->name ?? 'Takeaway' }} · {{ $ticket->fired_at?->diffForHumans() }}</span>
                    </div>
                    <div style="margin-top:12px; display:grid; gap:8px;">
                        @foreach ($ticket->items as $item)
                            <button wire:click="advance({{ $item->id }})"
                                style="text-align:left; border:1px solid #e5e5ea; border-radius:12px; padding:12px 14px; background:{{ $item->status === 'ready' ? '#eaf7ee' : ($item->status === 'preparing' ? '#fff4e0' : '#f5f5f7') }}; cursor:pointer; font-size:15px;">
                                {{ $item->qty }} × {{ $item->orderItem->name_snapshot_bn }}
                                <span style="float:right; color:#6e6e73; font-size:13px;">{{ $item->status }}</span>
                                @foreach ($item->orderItem->modifiers as $modifier)
                                    <div style="color:#b25000; font-size:14px; font-weight:600; margin-top:4px;">+ {{ $modifier->displayName() }}</div>
                                @endforeach
                                @if ($item->orderItem->note)
                                    <div style="color:#6e6e73; font-size:13px; margin-top:4px;">{{ $item->orderItem->note }}</div>
                                @endif
                            </button>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @empty
        <div style="background:#fff; border:1px solid #e5e5ea; border-radius:16px; padding:32px; text-align:center; color:#6e6e73;">
            No open tickets. The kitchen is clear.
        </div>
    @endforelse
</div>
