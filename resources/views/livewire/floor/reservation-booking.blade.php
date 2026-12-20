@php $bn = $locale !== 'en'; @endphp
<div class="mx-auto max-w-md">
    <header class="flex items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ $bn ? 'টেবিল রিজার্ভ করুন' : 'Reserve a table' }}</h1>
            <p class="mt-1 text-sm opacity-70">{{ $bn ? ($tenant->name_bn ?? $tenant->name) : $tenant->name }}</p>
        </div>
        <div class="flex overflow-hidden rounded-full border border-[var(--line)] text-sm">
            <button type="button" wire:click="setLocale('bn')" class="min-h-[44px] px-3 py-1.5 {{ $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">বাংলা</button>
            <button type="button" wire:click="setLocale('en')" class="min-h-[44px] px-3 py-1.5 {{ ! $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">EN</button>
        </div>
    </header>

    @if ($notice)
        <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">{{ $notice }}</div>
    @endif

    @if ($reservation)
        <div class="mt-6 rounded-2xl border border-[var(--line)] bg-white p-5">
            <h2 class="text-lg font-bold">{{ $bn ? 'আপনার রিজার্ভেশন' : 'Your reservation' }}</h2>
            <dl class="mt-3 space-y-2 text-sm">
                <div class="flex justify-between"><dt class="opacity-70">{{ $bn ? 'নাম' : 'Name' }}</dt><dd class="font-semibold">{{ $reservation->name }}</dd></div>
                <div class="flex justify-between"><dt class="opacity-70">{{ $bn ? 'সময়' : 'When' }}</dt><dd class="font-semibold">{{ $reservation->reserved_for->format('d M Y, h:i A') }}</dd></div>
                <div class="flex justify-between"><dt class="opacity-70">{{ $bn ? 'অতিথি' : 'Guests' }}</dt><dd class="font-semibold">{{ $reservation->party_size }}</dd></div>
                <div class="flex justify-between"><dt class="opacity-70">{{ $bn ? 'শাখা' : 'Branch' }}</dt><dd class="font-semibold">{{ $reservation->branch->name }}</dd></div>
                @if ($reservation->table)
                    <div class="flex justify-between"><dt class="opacity-70">{{ $bn ? 'টেবিল' : 'Table' }}</dt><dd class="font-semibold">{{ $reservation->table->name }}</dd></div>
                @endif
                <div class="flex justify-between"><dt class="opacity-70">{{ $bn ? 'অবস্থা' : 'Status' }}</dt><dd class="font-semibold">{{ $reservation->status }}</dd></div>
            </dl>
            <p class="mt-3 text-sm opacity-70">{{ $bn ? 'এই পেজের লিংকটি সংরক্ষণ করুন — এটি দিয়েই রিজার্ভেশন দেখা ও বাতিল করা যাবে।' : 'Keep this page link — it is your key to view or cancel this reservation.' }}</p>
            @if ($reservation->status === 'confirmed')
                <button type="button" wire:click="cancelReservation" class="mt-4 min-h-[44px] w-full rounded-xl border border-red-200 px-4 py-2 font-semibold text-red-700">{{ $bn ? 'রিজার্ভেশন বাতিল করুন' : 'Cancel reservation' }}</button>
            @endif
        </div>
    @else
        <div class="mt-6 rounded-2xl border border-[var(--line)] bg-white p-5">
            <label class="block text-sm font-semibold" for="branch">{{ $bn ? 'শাখা' : 'Branch' }}</label>
            <select id="branch" wire:model="branchId" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
                @foreach ($branches as $b)
                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                @endforeach
            </select>

            <div class="mt-4 grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-sm font-semibold" for="date">{{ $bn ? 'তারিখ' : 'Date' }}</label>
                    <input id="date" type="date" wire:model="date" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
                </div>
                <div>
                    <label class="block text-sm font-semibold" for="time">{{ $bn ? 'সময়' : 'Time' }}</label>
                    <input id="time" type="time" wire:model="time" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
                </div>
            </div>

            <label class="mt-4 block text-sm font-semibold" for="party">{{ $bn ? 'অতিথির সংখ্যা' : 'Guests' }}</label>
            <input id="party" type="number" min="1" max="50" wire:model="partySize" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">

            <label class="mt-4 block text-sm font-semibold" for="rname">{{ $bn ? 'নাম' : 'Name' }}</label>
            <input id="rname" type="text" wire:model="name" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
            <label class="mt-4 block text-sm font-semibold" for="rphone">{{ $bn ? 'মোবাইল নম্বর' : 'Mobile number' }}</label>
            <input id="rphone" type="tel" wire:model="phone" placeholder="01XXXXXXXXX" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
            <label class="mt-4 block text-sm font-semibold" for="rnotes">{{ $bn ? 'নোট (ঐচ্ছিক)' : 'Notes (optional)' }}</label>
            <input id="rnotes" type="text" wire:model="notes" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">

            <button type="button" wire:click="book" class="mt-5 min-h-[44px] w-full rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">
                {{ $waitlistMode ? ($bn ? 'ওয়েটলিস্টে যোগ দিন' : 'Join the waitlist') : ($bn ? 'রিজার্ভ করুন' : 'Reserve') }}
            </button>
        </div>
    @endif
</div>
