@php
    $bn = $locale !== 'en';
    $money = fn ($minor) => '৳'.number_format($minor / 100, 2);
@endphp
<div class="mx-auto max-w-2xl">
    <header class="flex items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ $bn ? 'আমার অ্যাকাউন্ট' : 'My account' }}</h1>
            <p class="mt-1 text-sm opacity-70">{{ $customer->name }} · {{ $customer->phone }}</p>
        </div>
        <div class="flex overflow-hidden rounded-full border border-[var(--line)] text-sm">
            <button type="button" wire:click="setLocale('bn')" class="min-h-[44px] px-3 py-1.5 {{ $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">বাংলা</button>
            <button type="button" wire:click="setLocale('en')" class="min-h-[44px] px-3 py-1.5 {{ ! $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">EN</button>
        </div>
    </header>

    @if ($notice)
        <div class="mt-4 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" role="status">{{ $notice }}</div>
    @endif

    <nav class="mt-5 flex flex-wrap gap-2 text-sm font-semibold">
        @foreach (['orders' => $bn ? 'অর্ডার' : 'Orders', 'reservations' => $bn ? 'রিজার্ভেশন' : 'Reservations', 'loyalty' => $bn ? 'লয়ালটি' : 'Loyalty', 'addresses' => $bn ? 'ঠিকানা' : 'Addresses', 'profile' => $bn ? 'প্রোফাইল' : 'Profile'] as $key => $label)
            <button type="button" wire:click="setTab('{{ $key }}')" class="min-h-[44px] rounded-full px-4 py-2 {{ $tab === $key ? 'bg-[var(--accent)] text-white' : 'border border-[var(--line)] bg-white' }}">{{ $label }}</button>
        @endforeach
        <button type="button" wire:click="logout" class="ml-auto min-h-[44px] rounded-full border border-[var(--line)] bg-white px-4 py-2">{{ $bn ? 'লগআউট' : 'Log out' }}</button>
    </nav>

    @if ($tab === 'orders')
        <div class="mt-5 space-y-3">
            @forelse ($orders as $order)
                <article class="rounded-2xl border border-[var(--line)] bg-white p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="font-semibold">{{ $bn ? 'অর্ডার' : 'Order' }} #{{ $order->id }}</h2>
                            <p class="text-sm opacity-70">{{ $order->placed_at?->format('d M Y, h:i A') }} · {{ $order->channel }} · {{ $order->order_status }}</p>
                        </div>
                        <button type="button" wire:click="reorder({{ $order->id }})" class="min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2 text-sm font-semibold">
                            {{ $bn ? 'আবার অর্ডার করুন' : 'Reorder' }}
                        </button>
                    </div>
                    @if ($order->order_status === 'completed' && $order->settlement()['status'] === 'paid' && ! in_array($order->id, $reviewedOrderIds))
                        @if ($reviewOrderId === $order->id)
                            <div class="mt-3 border-t border-[var(--line)] pt-3">
                                <div class="flex gap-1">
                                    @for ($star = 1; $star <= 5; $star++)
                                        <button type="button" wire:click="$set('reviewRating', {{ $star }})" class="min-h-[44px] min-w-[44px] text-2xl {{ $reviewRating >= $star ? 'text-amber-500' : 'text-neutral-300' }}">★</button>
                                    @endfor
                                </div>
                                <textarea wire:model="reviewBody" rows="2" placeholder="{{ $bn ? 'আপনার অভিজ্ঞতা লিখুন (ঐচ্ছিক)' : 'Tell us about your experience (optional)' }}" class="mt-2 w-full rounded-xl border border-[var(--line)] px-3 py-2"></textarea>
                                <button type="button" wire:click="submitReview" class="mt-2 min-h-[44px] rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">{{ $bn ? 'রিভিউ পাঠান' : 'Submit review' }}</button>
                            </div>
                        @else
                            <button type="button" wire:click="startReview({{ $order->id }})" class="mt-3 min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2 text-sm font-semibold">{{ $bn ? 'রিভিউ লিখুন' : 'Write a review' }}</button>
                        @endif
                    @endif
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($order->items as $item)
                            <li class="flex justify-between gap-3">
                                <span>{{ $item->qty }} × {{ $bn ? $item->name_snapshot_bn : $item->name_snapshot_en }}</span>
                                <span>{{ $money($item->line_total_minor) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </article>
            @empty
                <p class="rounded-2xl border border-[var(--line)] bg-white p-5 text-sm opacity-70">{{ $bn ? 'এখনো কোনো অর্ডার নেই।' : 'No orders yet.' }}</p>
            @endforelse
        </div>
    @elseif ($tab === 'reservations')
        <div class="mt-5 space-y-3">
            @forelse ($reservations as $r)
                <article class="rounded-2xl border border-[var(--line)] bg-white p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="font-semibold">{{ $r->reserved_for->format('d M Y, h:i A') }}</h2>
                            <p class="text-sm opacity-70">{{ $r->branch->name }} · {{ $r->party_size }} {{ $bn ? 'অতিথি' : 'guests' }}@if ($r->table) · {{ $bn ? 'টেবিল' : 'Table' }} {{ $r->table->name }}@endif · {{ $r->status }}</p>
                        </div>
                        @if ($r->status === 'confirmed')
                            <button type="button" wire:click="cancelReservation({{ $r->id }})" class="min-h-[44px] rounded-xl border border-red-200 px-3 py-2 text-sm font-semibold text-red-700">{{ $bn ? 'বাতিল করুন' : 'Cancel' }}</button>
                        @endif
                    </div>
                </article>
            @empty
                <p class="rounded-2xl border border-[var(--line)] bg-white p-5 text-sm opacity-70">{{ $bn ? 'এখনো কোনো রিজার্ভেশন নেই।' : 'No reservations yet.' }}</p>
            @endforelse
        </div>
    @elseif ($tab === 'loyalty')
        <div class="mt-5 rounded-2xl border border-[var(--line)] bg-white p-5">
            <p class="text-sm opacity-70">{{ $bn ? 'আপনার পয়েন্ট' : 'Your points' }}</p>
            <p class="mt-1 text-3xl font-bold">{{ $loyaltyBalance }}</p>
            <p class="mt-1 text-sm opacity-70">{{ $bn ? 'প্রতি ৳১০০ খরচে ১ পয়েন্ট · ১০০ পয়েন্ট = ৳৫০ ছাড়' : '1 point per ৳100 spent · 100 points = ৳50 off' }}</p>
        </div>
        <div class="mt-3 space-y-2">
            @forelse ($loyaltyHistory as $tx)
                <div class="flex justify-between rounded-2xl border border-[var(--line)] bg-white px-4 py-3 text-sm">
                    <span>{{ $tx->created_at->format('d M Y') }} · {{ $tx->reason }}</span>
                    <span class="font-semibold {{ $tx->points_delta >= 0 ? 'text-green-700' : 'text-red-700' }}">{{ $tx->points_delta >= 0 ? '+' : '' }}{{ $tx->points_delta }}</span>
                </div>
            @empty
                <p class="rounded-2xl border border-[var(--line)] bg-white p-5 text-sm opacity-70">{{ $bn ? 'এখনো কোনো পয়েন্ট নেই।' : 'No points yet.' }}</p>
            @endforelse
        </div>
    @elseif ($tab === 'addresses')
        <div class="mt-5 space-y-3">
            @foreach ($addresses as $address)
                <article class="rounded-2xl border border-[var(--line)] bg-white p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="font-semibold">{{ $address->label }} @if ($address->is_default)<span class="ml-1 rounded-full bg-green-50 px-2 py-0.5 text-xs font-medium text-green-900">{{ $bn ? 'ডিফল্ট' : 'Default' }}</span>@endif</h2>
                            <p class="mt-1 text-sm opacity-80">{{ $address->address }}@if ($address->zone) · {{ $address->zone }}@endif</p>
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-2 text-sm font-semibold">
                        <button type="button" wire:click="editAddress({{ $address->id }})" class="min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2">{{ $bn ? 'সম্পাদনা' : 'Edit' }}</button>
                        @unless ($address->is_default)
                            <button type="button" wire:click="makeDefaultAddress({{ $address->id }})" class="min-h-[44px] rounded-xl border border-[var(--line)] px-3 py-2">{{ $bn ? 'ডিফল্ট করুন' : 'Make default' }}</button>
                        @endunless
                        <button type="button" wire:click="deleteAddress({{ $address->id }})" class="min-h-[44px] rounded-xl border border-red-200 px-3 py-2 text-red-700">{{ $bn ? 'মুছুন' : 'Delete' }}</button>
                    </div>
                </article>
            @endforeach

            <div class="rounded-2xl border border-[var(--line)] bg-white p-5">
                <h2 class="font-semibold">{{ $editingAddressId ? ($bn ? 'ঠিকানা সম্পাদনা করুন' : 'Edit address') : ($bn ? 'নতুন ঠিকানা' : 'New address') }}</h2>
                <label class="mt-3 block text-sm font-semibold" for="label">{{ $bn ? 'লেবেল' : 'Label' }}</label>
                <input id="label" type="text" wire:model="addressLabel" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
                <label class="mt-3 block text-sm font-semibold" for="address">{{ $bn ? 'ঠিকানা' : 'Address' }}</label>
                <textarea id="address" wire:model="addressText" rows="2" class="mt-1 w-full rounded-xl border border-[var(--line)] px-3 py-2"></textarea>
                <label class="mt-3 block text-sm font-semibold" for="zone">{{ $bn ? 'এলাকা / জোন' : 'Area / zone' }}</label>
                <input id="zone" type="text" wire:model="addressZone" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
                <button type="button" wire:click="saveAddress" class="mt-4 min-h-[44px] w-full rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">{{ $bn ? 'সংরক্ষণ করুন' : 'Save address' }}</button>
            </div>
        </div>
    @else
        <div class="mt-5 rounded-2xl border border-[var(--line)] bg-white p-5">
            <label class="block text-sm font-semibold" for="pname">{{ $bn ? 'নাম' : 'Name' }}</label>
            <input id="pname" type="text" wire:model="name" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
            <label class="mt-4 block text-sm font-semibold" for="pemail">{{ $bn ? 'ইমেইল (ঐচ্ছিক)' : 'Email (optional)' }}</label>
            <input id="pemail" type="email" wire:model="email" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
            <label class="mt-4 block text-sm font-semibold" for="ppassword">{{ $bn ? 'নতুন পাসওয়ার্ড (ঐচ্ছিক)' : 'New password (optional)' }}</label>
            <input id="ppassword" type="password" wire:model="newPassword" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
            <button type="button" wire:click="saveProfile" class="mt-4 min-h-[44px] w-full rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">{{ $bn ? 'সংরক্ষণ করুন' : 'Save' }}</button>
        </div>
    @endif
</div>
