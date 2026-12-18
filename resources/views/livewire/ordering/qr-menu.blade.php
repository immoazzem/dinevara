@php
    $bn = $locale !== 'en';
    $money = fn ($minor) => '৳'.number_format($minor / 100, 2);
@endphp
<div>
    <header class="flex items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ $bn ? ($tenant->name_bn ?? $tenant->name) : $tenant->name }}</h1>
            <p class="mt-1 text-sm opacity-70">{{ $bn ? 'টেবিল' : 'Table' }} {{ $table->name }} · {{ $branch->name }}</p>
        </div>
        <div class="flex overflow-hidden rounded-full border border-[var(--line)] text-sm">
            <button type="button" wire:click="setLocale('bn')" class="px-3 py-1.5 {{ $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">বাংলা</button>
            <button type="button" wire:click="setLocale('en')" class="px-3 py-1.5 {{ ! $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">EN</button>
        </div>
    </header>

    @if ($notice)
        <div class="mt-4 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" role="status">{{ $notice }}</div>
    @endif

    @if (! $session)
        <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            {{ $bn ? 'আপনার টেবিল এখনো খোলা হয়নি। মেনু দেখতে পারেন; অর্ডার করতে কর্মীদের টেবিল খুলতে বলুন।' : 'Your table is not open yet. You can browse the menu; please ask our staff to open your table to order.' }}
        </div>
    @endif

    <div class="mt-4 grid grid-cols-2 gap-3">
        <button type="button" wire:click="callWaiter" class="min-h-[44px] rounded-xl border border-[var(--line)] bg-white px-4 py-2 font-semibold">
            {{ $bn ? 'ওয়েটার ডাকুন' : 'Call waiter' }}
            @if ($openRequests->contains('type', 'waiter'))<span class="ml-1 text-green-700">✓</span>@endif
        </button>
        <button type="button" wire:click="requestBill" class="min-h-[44px] rounded-xl border border-[var(--line)] bg-white px-4 py-2 font-semibold">
            {{ $bn ? 'বিল চাই' : 'Request bill' }}
            @if ($openRequests->contains('type', 'bill'))<span class="ml-1 text-green-700">✓</span>@endif
        </button>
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
                                <div class="mt-2 flex flex-wrap gap-1.5 text-xs">
                                    @foreach ($product->dietary_tags ?? [] as $tag)
                                        <span class="rounded-full bg-green-50 px-2 py-0.5 font-medium text-green-900">{{ $tag }}</span>
                                    @endforeach
                                    @if ($product->allergens_verified)
                                        @foreach ($product->allergens ?? [] as $allergen)
                                            <span class="rounded-full bg-amber-50 px-2 py-0.5 font-medium text-amber-900">{{ $bn ? 'আছে:' : 'Contains:' }} {{ $allergen }}</span>
                                        @endforeach
                                    @else
                                        <span class="rounded-full bg-neutral-100 px-2 py-0.5 font-medium">{{ $bn ? 'অ্যালার্জেন নিশ্চিত নয় — কর্মীদের জিজ্ঞাসা করুন' : 'Allergens not confirmed — ask staff' }}</span>
                                    @endif
                                </div>
                            </div>
                            <div class="text-right">
                                <div class="font-bold">{{ $money($product->priceForBranch($branch)) }}</div>
                                <button type="button" wire:click="selectProduct({{ $product->id }})" class="mt-2 min-h-[44px] rounded-full bg-[var(--accent)] px-4 py-2 text-sm font-semibold text-white">
                                    {{ $bn ? 'যোগ করুন' : 'Add' }}
                                </button>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @endforeach

    @if ($selected)
        @php $groups = $selected->modifierGroups->merge($selected->category->modifierGroups)->unique('id'); @endphp
        <div class="fixed inset-0 z-40 bg-black/40" wire:click="closeProduct"></div>
        <div class="fixed inset-x-0 bottom-0 z-50 mx-auto max-w-[560px] rounded-t-3xl bg-white p-5 shadow-xl">
            <div class="flex items-start justify-between gap-3">
                <h3 class="text-lg font-bold">{{ $bn ? $selected->name_bn : $selected->name_en }}</h3>
                <button type="button" wire:click="closeProduct" class="rounded-full border border-[var(--line)] px-3 py-1 text-sm">✕</button>
            </div>
            @foreach ($groups as $group)
                <fieldset class="mt-4">
                    <legend class="font-semibold">{{ $bn ? $group->name_bn : $group->name_en }}@if ($group->is_required) <span class="text-red-600">*</span>@endif</legend>
                    <div class="mt-2 space-y-2">
                        @foreach ($group->modifiers as $modifier)
                            <label class="flex min-h-[44px] items-center justify-between gap-3 rounded-xl border border-[var(--line)] px-3 py-2 {{ $modifier->is_available ? '' : 'opacity-40' }}">
                                <span class="flex items-center gap-2">
                                    <input type="checkbox" wire:model="selectedModifiers" value="{{ $modifier->id }}" @disabled(! $modifier->is_available) class="h-5 w-5">
                                    {{ $bn ? $modifier->name_bn : $modifier->name_en }}
                                </span>
                                <span class="text-sm">{{ $modifier->price_delta_minor > 0 ? '+'.$money($modifier->price_delta_minor) : ($bn ? 'ফ্রি' : 'Free') }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endforeach
            <div class="mt-4 flex items-center gap-3">
                <label class="font-semibold">{{ $bn ? 'পরিমাণ' : 'Qty' }}</label>
                <input type="number" wire:model="selectedQty" min="1" max="20" class="w-20 rounded-xl border border-[var(--line)] px-3 py-2">
            </div>
            <input type="text" wire:model="selectedNote" placeholder="{{ $bn ? 'বিশেষ নির্দেশ (ঐচ্ছিক)' : 'Special note (optional)' }}" class="mt-3 w-full rounded-xl border border-[var(--line)] px-3 py-2">
            <button type="button" wire:click="addToCart" class="mt-4 min-h-[48px] w-full rounded-full bg-[var(--accent)] px-4 py-3 font-semibold text-white">
                {{ $bn ? 'কার্টে যোগ করুন' : 'Add to cart' }}
            </button>
        </div>
    @endif

    @if ($cartLines !== [])
        <section class="mt-8 rounded-2xl border border-[var(--line)] bg-white p-4">
            <h2 class="font-bold">{{ $bn ? 'আপনার অর্ডার' : 'Your order' }}</h2>
            <ul class="mt-3 space-y-2 text-sm">
                @foreach ($cartLines as $key => $entry)
                    <li class="flex items-center justify-between gap-3">
                        <span>{{ $entry['line']['qty'] }} × {{ $bn ? $entry['priced']['product']->name_bn : $entry['priced']['product']->name_en }}
                            @if ($entry['priced']['modifiers']->isNotEmpty())
                                <span class="opacity-60">({{ $entry['priced']['modifiers']->map(fn ($m) => $bn ? $m->name_bn : $m->name_en)->join(', ') }})</span>
                            @endif
                        </span>
                        <span class="flex items-center gap-2">{{ $money($entry['priced']['line_total_minor']) }}
                            <button type="button" wire:click="removeLine('{{ $key }}')" class="rounded-full border border-[var(--line)] px-2 py-0.5">✕</button>
                        </span>
                    </li>
                @endforeach
            </ul>
            <div class="mt-3 flex items-center justify-between border-t border-[var(--line)] pt-3 font-bold">
                <span>{{ $bn ? 'সাবটোটাল' : 'Subtotal' }}</span><span>{{ $money($cartTotal) }}</span>
            </div>
            <p class="mt-1 text-xs opacity-60">{{ $bn ? 'ভ্যাট বিলের সময় যোগ হবে।' : 'VAT is added on the bill.' }}</p>
        </section>

        <div class="fixed inset-x-0 bottom-0 z-30 mx-auto max-w-[560px] p-4">
            <button type="button" wire:click="submitOrder" wire:loading.attr="disabled" class="min-h-[52px] w-full rounded-full bg-[var(--accent)] px-4 py-3 font-semibold text-white shadow-lg">
                {{ $bn ? 'অর্ডার পাঠান' : 'Place order' }} · {{ $money($cartTotal) }}
            </button>
        </div>
    @endif
</div>
