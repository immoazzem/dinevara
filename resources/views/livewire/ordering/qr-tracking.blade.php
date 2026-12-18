@php
    $bn = $locale !== 'en';
    $money = fn ($minor) => '৳'.number_format($minor / 100, 2);
    $statusLabel = function (string $status) use ($bn) {
        return match ($status) {
            'queued' => $bn ? 'রান্নাঘরে পৌঁছেছে' : 'Received by kitchen',
            'preparing' => $bn ? 'রান্না হচ্ছে' : 'Preparing',
            'partially_ready' => $bn ? 'কিছু তৈরি' : 'Partly ready',
            'ready' => $bn ? 'তৈরি — আসছে' : 'Ready — on its way',
            'partially_served' => $bn ? 'কিছু পরিবেশিত' : 'Partly served',
            'served' => $bn ? 'পরিবেশিত' : 'Served',
            default => $status,
        };
    };
    $steps = ['queued', 'preparing', 'ready', 'served'];
    $stepIndex = fn (string $status) => match ($status) {
        'queued' => 0,
        'preparing' => 1,
        'partially_ready', 'ready' => 2,
        'partially_served', 'served' => 3,
        default => 0,
    };
@endphp
<div wire:poll.5s x-data x-init="window.dinevaraRealtime?.('qr-session.{{ $session?->id }}', ['ticket.updated', 'service.request', 'order.placed'], () => $wire.$refresh(), $el.querySelector('[data-connection-badge]'))">
    <header class="flex items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ $bn ? 'অর্ডার ট্র্যাকিং' : 'Order tracking' }}</h1>
            <p class="mt-1 text-sm opacity-70">{{ $bn ? 'টেবিল' : 'Table' }} {{ $session?->table?->name }} · {{ $bn ? 'অর্ডার' : 'Order' }} #{{ $order->id }}</p>
        </div>
        <div class="flex overflow-hidden rounded-full border border-[var(--line)] text-sm">
            <button type="button" wire:click="setLocale('bn')" class="px-3 py-1.5 {{ $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">বাংলা</button>
            <button type="button" wire:click="setLocale('en')" class="px-3 py-1.5 {{ ! $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">EN</button>
        </div>
    </header>

    @if ($notice)
        <div class="mt-4 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" role="status">{{ $notice }}</div>
    @endif

    <section class="mt-5 rounded-2xl border border-[var(--line)] bg-white p-4">
        <div class="flex items-center justify-between">
            <h2 class="font-bold">{{ $statusLabel($order->fulfilment_status) }}</h2>
            <span class="text-xs opacity-60" data-connection-badge data-live-text="{{ $bn ? 'রিয়েলটাইম চলছে' : 'Realtime live' }}" data-polling-text="{{ $bn ? 'পোলিং চলছে' : 'Polling live' }}">{{ $bn ? 'পোলিং চলছে' : 'Polling live' }}</span>
        </div>
        <ol class="mt-4 flex items-center gap-1" aria-label="Progress">
            @foreach ($steps as $i => $step)
                <li class="h-2 flex-1 rounded-full {{ $i <= $stepIndex($order->fulfilment_status) ? 'bg-[var(--accent)]' : 'bg-neutral-200' }}"></li>
            @endforeach
        </ol>
        <ul class="mt-4 space-y-2 text-sm">
            @foreach ($order->items->whereNull('voided_at') as $item)
                <li class="flex items-center justify-between gap-3">
                    <span>{{ $item->qty }} × {{ $bn ? $item->name_snapshot_bn : $item->name_snapshot_en }}
                        @if ($item->modifiers->isNotEmpty())
                            <span class="opacity-60">({{ $item->modifiers->map(fn ($m) => $bn ? $m->name_snapshot_bn : $m->name_snapshot)->join(', ') }})</span>
                        @endif
                    </span>
                    <span class="rounded-full bg-neutral-100 px-2 py-0.5 text-xs font-medium">{{ $statusLabel($item->fulfilment_status) }}</span>
                </li>
            @endforeach
        </ul>
        <div class="mt-3 flex items-center justify-between border-t border-[var(--line)] pt-3 font-bold">
            <span>{{ $bn ? 'সাবটোটাল' : 'Subtotal' }}</span><span>{{ $money($order->subtotalMinor()) }}</span>
        </div>
    </section>

    @if ($sessionOrders->count() > 1)
        <section class="mt-5">
            <h2 class="font-bold">{{ $bn ? 'এই টেবিলের সব অর্ডার' : 'All orders at this table' }}</h2>
            <div class="mt-3 space-y-3">
                @foreach ($sessionOrders as $sessionOrder)
                    <article class="rounded-2xl border border-[var(--line)] bg-white p-4 text-sm">
                        <div class="flex items-center justify-between">
                            <span class="font-semibold">#{{ $sessionOrder->id }}</span>
                            <span>{{ $statusLabel($sessionOrder->fulfilment_status) }} · {{ $money($sessionOrder->subtotalMinor()) }}</span>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    @if ($sessionActive)
    <div class="mt-5 grid grid-cols-2 gap-3">
        <button type="button" wire:click="callWaiter" class="min-h-[44px] rounded-xl border border-[var(--line)] bg-white px-4 py-2 font-semibold">
            {{ $bn ? 'ওয়েটার ডাকুন' : 'Call waiter' }}
            @if ($openRequests->contains('type', 'waiter'))<span class="ml-1 text-green-700">✓</span>@endif
        </button>
        <button type="button" wire:click="requestBill" class="min-h-[44px] rounded-xl border border-[var(--line)] bg-white px-4 py-2 font-semibold">
            {{ $bn ? 'বিল চাই' : 'Request bill' }}
            @if ($openRequests->contains('type', 'bill'))<span class="ml-1 text-green-700">✓</span>@endif
        </button>
    </div>
    @else
    <p class="mt-5 rounded-xl border border-[var(--line)] bg-white px-4 py-3 text-center font-semibold">
        {{ $bn ? 'এই টেবিল সেশন শেষ হয়েছে। ধন্যবাদ!' : 'This table session has ended. Thank you!' }}
    </p>
    @endif

    @if ($sessionActive)
    <a href="{{ route('qr.menu', ['tenant' => $tenant->slug, 'table' => $tableId]) }}" class="mt-5 block min-h-[48px] rounded-full bg-[var(--accent)] px-4 py-3 text-center font-semibold text-white">
        {{ $bn ? 'আরো অর্ডার করুন' : 'Order more' }}
    </a>
    @endif
</div>
