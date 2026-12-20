@php
    $bn = $locale !== 'en';
    $money = fn ($minor) => '৳'.number_format($minor / 100, 2);
@endphp
<div class="mx-auto max-w-3xl">
    <header class="flex items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ $bn ? ($tenant->name_bn ?? $tenant->name) : $tenant->name }}</h1>
            <p class="mt-1 text-sm opacity-70">{{ $bn ? 'অনলাইন অর্ডার — পিকআপ বা ডেলিভারি' : 'Online ordering — pickup or delivery' }}</p>
        </div>
        <div class="flex overflow-hidden rounded-full border border-[var(--line)] text-sm">
            <button type="button" wire:click="setLocale('bn')" class="min-h-[44px] px-3 py-1.5 {{ $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">বাংলা</button>
            <button type="button" wire:click="setLocale('en')" class="min-h-[44px] px-3 py-1.5 {{ ! $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">EN</button>
        </div>
    </header>

    @if ($notice)
        <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">{{ $notice }}</div>
    @endif

    <div class="mt-4 flex flex-wrap gap-2">
        @foreach ($branches as $b)
            <button type="button" wire:click="setBranch({{ $b->id }})" class="min-h-[44px] rounded-full px-4 py-2 text-sm font-semibold {{ $branchId === $b->id ? 'bg-[var(--accent)] text-white' : 'border border-[var(--line)] bg-white' }}">{{ $b->name }}</button>
        @endforeach
    </div>

    @foreach ($menu as $category)
        <section class="mt-8">
            <h2 class="text-xl font-bold">{{ $bn ? $category->name_bn : $category->name_en }}</h2>
            <div class="mt-3 space-y-3">
                @foreach ($category->products as $product)
                    <article class="rounded-2xl border border-[var(--line)] bg-white p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="font-semibold">{{ $bn ? $product->name_bn : $product->name_en }}</h3>
                                <p class="mt-1 text-sm opacity-70">{{ $bn ? $product->description_bn : $product->description_en }}</p>
                            </div>
                            <button type="button" wire:click="selectProduct({{ $product->id }})" class="min-h-[44px] shrink-0 rounded-xl border border-[var(--line)] px-3 py-2 text-sm font-semibold">{{ $bn ? 'যোগ করুন' : 'Add' }}</button>
                        </div>
                        @if ($selectedProductId === $product->id)
                            <div class="mt-3 border-t border-[var(--line)] pt-3">
                                @foreach ($product->modifierGroups ?? [] as $group)
                                    <p class="mt-2 text-sm font-semibold">{{ $bn ? $group->name_bn : $group->name_en }}</p>
                                    <div class="mt-1 flex flex-wrap gap-2">
                                        @foreach ($group->modifiers as $modifier)
                                            <label class="flex items-center gap-2 rounded-full border border-[var(--line)] px-3 py-1.5 text-sm">
                                                <input type="checkbox" wire:model="selectedModifiers" value="{{ $modifier->id }}">
                                                {{ $bn ? $modifier->name_bn : $modifier->name_en }} (+{{ $money($modifier->price_delta_minor) }})
                                            </label>
                                        @endforeach
                                    </div>
                                @endforeach
                                <div class="mt-3 flex items-center gap-3">
                                    <label class="text-sm font-semibold" for="qty">{{ $bn ? 'পরিমাণ' : 'Qty' }}</label>
                                    <input id="qty" type="number" min="1" max="50" wire:model="selectedQty" class="min-h-[44px] w-20 rounded-xl border border-[var(--line)] px-3 py-2">
                                    <button type="button" wire:click="addToCart" class="min-h-[44px] rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">{{ $bn ? 'কার্টে যোগ করুন' : 'Add to cart' }}</button>
                                </div>
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @endforeach

    <section class="mt-10 rounded-2xl border border-[var(--line)] bg-white p-5">
        <h2 class="text-lg font-bold">{{ $bn ? 'আপনার কার্ট' : 'Your cart' }}</h2>
        @forelse ($cart as $i => $line)
            <div class="mt-2 flex items-center justify-between gap-3 text-sm">
                <span>{{ $line['qty'] }} × {{ $bn ? $priced[$i]['product']->name_bn : $priced[$i]['product']->name_en }}</span>
                <span class="flex items-center gap-3">
                    {{ $money($priced[$i]['line_total_minor']) }}
                    <button type="button" wire:click="removeLine({{ $i }})" class="font-semibold text-red-700 underline">{{ $bn ? 'বাদ দিন' : 'Remove' }}</button>
                </span>
            </div>
        @empty
            <p class="mt-2 text-sm opacity-70">{{ $bn ? 'কার্ট খালি।' : 'Cart is empty.' }}</p>
        @endforelse
        <div class="mt-3 flex justify-between border-t border-[var(--line)] pt-3 font-semibold">
            <span>{{ $bn ? 'সাবটোটাল' : 'Subtotal' }}</span><span>{{ $money($subtotal) }}</span>
        </div>
        @if ($fulfilment === 'delivery' && $zone)
            <div class="mt-1 flex justify-between text-sm">
                <span>{{ $bn ? 'ডেলিভারি চার্জ' : 'Delivery fee' }}</span><span>{{ $money($zone->fee_minor) }}</span>
            </div>
            @if ($subtotal < $zone->min_order_minor)
                <p class="mt-2 text-sm text-amber-800">{{ $bn ? 'এই এলাকার জন্য সর্বনিম্ন অর্ডার' : 'Minimum order for this area:' }} {{ $money($zone->min_order_minor) }}</p>
            @endif
        @endif

        <div class="mt-5 grid grid-cols-2 gap-2">
            <button type="button" wire:click="$set('fulfilment', 'pickup')" class="min-h-[44px] rounded-xl px-4 py-2 font-semibold {{ $fulfilment === 'pickup' ? 'bg-[var(--accent)] text-white' : 'border border-[var(--line)]' }}">{{ $bn ? 'পিকআপ' : 'Pickup' }}</button>
            <button type="button" wire:click="$set('fulfilment', 'delivery')" class="min-h-[44px] rounded-xl px-4 py-2 font-semibold {{ $fulfilment === 'delivery' ? 'bg-[var(--accent)] text-white' : 'border border-[var(--line)]' }}">{{ $bn ? 'ডেলিভারি' : 'Delivery' }}</button>
        </div>

        @if ($fulfilment === 'delivery')
            <label class="mt-4 block text-sm font-semibold" for="zone">{{ $bn ? 'ডেলিভারি এলাকা' : 'Delivery area' }}</label>
            <select id="zone" wire:model="zoneId" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
                <option value="">{{ $bn ? 'এলাকা বেছে নিন' : 'Choose your area' }}</option>
                @foreach ($zones as $z)
                    <option value="{{ $z->id }}">{{ $bn ? ($z->name_bn ?? $z->name_en) : $z->name_en }} — {{ $money($z->fee_minor) }}</option>
                @endforeach
            </select>

            @if ($customer && $customer->addresses->isNotEmpty())
                <label class="mt-4 block text-sm font-semibold" for="saved">{{ $bn ? 'সংরক্ষিত ঠিকানা' : 'Saved address' }}</label>
                <select id="saved" wire:model="addressId" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
                    <option value="">{{ $bn ? 'নতুন ঠিকানা লিখুন' : 'Write a new address' }}</option>
                    @foreach ($customer->addresses as $a)
                        <option value="{{ $a->id }}">{{ $a->label }} — {{ $a->address }}</option>
                    @endforeach
                </select>
            @endif

            <label class="mt-4 block text-sm font-semibold" for="address">{{ $bn ? 'ঠিকানা' : 'Address' }}</label>
            <textarea id="address" wire:model="addressText" rows="2" class="mt-1 w-full rounded-xl border border-[var(--line)] px-3 py-2"></textarea>
        @endif

        <label class="mt-4 block text-sm font-semibold" for="gname">{{ $bn ? 'নাম' : 'Name' }}</label>
        <input id="gname" type="text" wire:model="guestName" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
        <label class="mt-4 block text-sm font-semibold" for="gphone">{{ $bn ? 'মোবাইল নম্বর' : 'Mobile number' }}</label>
        <input id="gphone" type="tel" wire:model="guestPhone" placeholder="01XXXXXXXXX" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
        <label class="mt-4 block text-sm font-semibold" for="notes">{{ $bn ? 'নোট (ঐচ্ছিক)' : 'Notes (optional)' }}</label>
        <input id="notes" type="text" wire:model="notes" class="mt-1 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">

        @if ($customer && $loyaltyBalance >= 100)
            <label class="mt-4 flex items-center gap-2 text-sm font-semibold">
                <input type="checkbox" wire:model="redeemPoints">
                {{ $bn ? 'লয়ালটি পয়েন্ট ব্যবহার করুন' : 'Use loyalty points' }} ({{ $loyaltyBalance }} {{ $bn ? 'পয়েন্ট আছে' : 'points available' }})
            </label>
        @endif

        <button type="button" wire:click="placeOrder" class="mt-5 min-h-[44px] w-full rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">
            {{ $bn ? 'অর্ডার করুন' : 'Place order' }}
        </button>
        <p class="mt-2 text-center text-sm opacity-70">{{ $bn ? 'পেমেন্ট পিকআপ/ডেলিভারির সময় নগদে।' : 'Pay in cash at pickup or delivery.' }}</p>
    </section>
</div>
