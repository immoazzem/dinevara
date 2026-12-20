<div class="mx-auto w-full max-w-6xl">
    <h1 class="text-2xl font-bold tracking-tight">Reservations — {{ $branch->name }}</h1>
    <p class="mt-1 text-sm opacity-70">Today's bookings and the waitlist. Seating opens a real table session.</p>

    @if ($notice)
        <div class="mt-4 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" role="status">{{ $notice }}</div>
    @endif

    <section class="mt-6">
        <h2 class="text-lg font-bold">Today's reservations</h2>
        <div class="mt-3 space-y-3">
            @forelse ($reservations as $r)
                <article class="rounded-2xl border border-[var(--line)] bg-white p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="font-semibold">{{ $r->name }} · {{ $r->party_size }} guests</h3>
                            <p class="text-sm opacity-70">{{ $r->reserved_for->format('h:i A') }} · {{ $r->phone }}@if ($r->table) · Table {{ $r->table->name }}@endif · <strong>{{ $r->status }}</strong></p>
                            @if ($r->notes)<p class="text-sm opacity-80">{{ $r->notes }}</p>@endif
                        </div>
                        @if ($r->status === 'confirmed')
                            <div class="flex flex-wrap gap-2">
                                <button type="button" wire:click="seat({{ $r->id }})" class="min-h-[44px] rounded-xl bg-[var(--accent)] px-3 py-2 text-sm font-semibold text-white">Seat</button>
                                <button type="button" wire:click="noShow({{ $r->id }})" class="min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2 text-sm font-semibold">No-show</button>
                                <button type="button" wire:click="cancel({{ $r->id }})" class="min-h-[44px] rounded-xl border border-red-200 px-3 py-2 text-sm font-semibold text-red-700">Cancel</button>
                            </div>
                        @endif
                    </div>
                </article>
            @empty
                <p class="rounded-2xl border border-[var(--line)] bg-white p-5 text-sm opacity-70">No reservations today.</p>
            @endforelse
        </div>
    </section>

    <section class="mt-8">
        <h2 class="text-lg font-bold">Waitlist</h2>
        <div class="mt-3 rounded-2xl border border-[var(--line)] bg-white p-4">
            <div class="flex flex-wrap items-end gap-2">
                <input type="text" wire:model="walkinName" placeholder="Name" class="min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2">
                <input type="tel" wire:model="walkinPhone" placeholder="Phone" class="min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2">
                <input type="number" min="1" max="50" wire:model="walkinParty" class="min-h-[44px] w-20 rounded-xl border border-[var(--line)] px-3 py-2">
                <button type="button" wire:click="addWalkin" class="min-h-[44px] rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">Add walk-in</button>
            </div>
        </div>
        <div class="mt-3 space-y-3">
            @forelse ($waitlist as $w)
                <article class="rounded-2xl border border-[var(--line)] bg-white p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="font-semibold">{{ $w->name }} · {{ $w->party_size }} guests</h3>
                            <p class="text-sm opacity-70">{{ $w->phone }} · waiting since {{ $w->created_at->format('h:i A') }} · <strong>{{ $w->status }}</strong></p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($w->status === 'waiting')
                                <button type="button" wire:click="notify({{ $w->id }})" class="min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2 text-sm font-semibold">Notify</button>
                            @endif
                            @foreach ($freeTables->where('seats', '>=', $w->party_size)->take(3) as $t)
                                <button type="button" wire:click="seatWaitlist({{ $w->id }}, {{ $t->id }})" class="min-h-[44px] rounded-xl bg-[var(--accent)] px-3 py-2 text-sm font-semibold text-white">Seat at {{ $t->name }}</button>
                            @endforeach
                            <button type="button" wire:click="expire({{ $w->id }})" class="min-h-[44px] rounded-xl border border-red-200 px-3 py-2 text-sm font-semibold text-red-700">Expire</button>
                        </div>
                    </div>
                </article>
            @empty
                <p class="rounded-2xl border border-[var(--line)] bg-white p-5 text-sm opacity-70">The waitlist is empty.</p>
            @endforelse
        </div>
    </section>
</div>
