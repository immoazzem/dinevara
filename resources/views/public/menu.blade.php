@extends('public.layout')

@section('title', $locale === 'en' ? 'Menu' : 'মেনু')

@section('content')
<section class="mx-auto max-w-6xl px-4 py-10 sm:px-6" aria-labelledby="menu-heading">
    <h1 id="menu-heading" class="display text-4xl font-semibold">{{ $locale === 'en' ? 'Menu' : 'মেনু' }}</h1>
    <p class="mt-2 text-[var(--muted)]">{{ $locale === 'en' ? 'Prices and availability update live from the kitchen.' : 'দাম ও প্রাপ্যতা রান্নাঘর থেকে সরাসরি হালনাগাদ হয়।' }} · {{ $branch->name }}</p>

    @if ($branches->count() > 1)
        <nav class="mt-4 flex flex-wrap gap-2" aria-label="{{ $locale === 'en' ? 'Branch' : 'শাখা' }}">
            @foreach ($branches as $b)
                <a href="{{ request()->fullUrlWithQuery(['branch' => $b->slug]) }}" @if ($b->id === $branch->id) aria-current="true" @endif class="rounded-full border border-[var(--line)] px-4 py-1.5 text-sm font-medium {{ $b->id === $branch->id ? 'btn-primary' : 'bg-white' }}">{{ $b->name }}</a>
            @endforeach
        </nav>
    @endif

    <form method="get" class="mt-6 grid gap-3 rounded-3xl bg-white p-4 ring-1 ring-[var(--line)] sm:grid-cols-2 lg:grid-cols-5" role="search">
        <input type="hidden" name="branch" value="{{ $branch->slug }}">
        <div class="lg:col-span-2">
            <label for="q" class="text-sm font-semibold">{{ $locale === 'en' ? 'Search' : 'খুঁজুন' }}</label>
            <input id="q" name="q" type="search" value="{{ $filters['q'] }}" placeholder="{{ $locale === 'en' ? 'e.g. kacchi' : 'যেমন: কাচ্চি' }}" class="mt-1 w-full rounded-xl border border-[var(--line)] px-3 py-2">
        </div>
        <div>
            <label for="category" class="text-sm font-semibold">{{ $locale === 'en' ? 'Category' : 'বিভাগ' }}</label>
            <select id="category" name="category" class="mt-1 w-full rounded-xl border border-[var(--line)] px-3 py-2">
                <option value="">{{ $locale === 'en' ? 'All' : 'সব' }}</option>
                @foreach ($allCategories as $c)
                    <option value="{{ $c->id }}" @selected($filters['category'] == $c->id)>{{ $locale === 'en' ? $c->name_en : $c->name_bn }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="dietary" class="text-sm font-semibold">{{ $locale === 'en' ? 'Dietary' : 'খাদ্য ধরন' }}</label>
            <select id="dietary" name="dietary" class="mt-1 w-full rounded-xl border border-[var(--line)] px-3 py-2">
                <option value="">{{ $locale === 'en' ? 'Any' : 'যেকোনো' }}</option>
                @foreach ($dietaryTags as $tag)
                    <option value="{{ $tag }}" @selected($filters['dietary'] === $tag)>{{ $tag }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="avoid" class="text-sm font-semibold">{{ $locale === 'en' ? 'Avoid allergen' : 'অ্যালার্জেন এড়ান' }}</label>
            <select id="avoid" name="avoid" class="mt-1 w-full rounded-xl border border-[var(--line)] px-3 py-2">
                <option value="">{{ $locale === 'en' ? 'None' : 'কোনোটি নয়' }}</option>
                @foreach ($allergens as $tag)
                    <option value="{{ $tag }}" @selected($filters['avoid'] === $tag)>{{ $tag }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="spice" class="text-sm font-semibold">{{ $locale === 'en' ? 'Max spice' : 'সর্বোচ্চ ঝাল' }}</label>
            <select id="spice" name="spice" class="mt-1 w-full rounded-xl border border-[var(--line)] px-3 py-2">
                <option value="">{{ $locale === 'en' ? 'Any' : 'যেকোনো' }}</option>
                @for ($i = 0; $i <= 3; $i++)
                    <option value="{{ $i }}" @selected($filters['spice'] !== '' && (int) $filters['spice'] === $i)>{{ str_repeat('🌶', $i) ?: ($locale === 'en' ? 'No spice' : 'ঝাল ছাড়া') }}</option>
                @endfor
            </select>
        </div>
        <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-5">
            <button type="submit" class="btn-primary rounded-xl px-5 py-2.5 font-semibold">{{ $locale === 'en' ? 'Filter' : 'ছাঁকুন' }}</button>
            <a href="{{ route('public.menu', ['tenant' => $tenant->slug, 'branch' => $branch->slug]) }}" class="rounded-xl border border-[var(--line)] px-5 py-2.5 font-semibold">{{ $locale === 'en' ? 'Reset' : 'রিসেট' }}</a>
        </div>
    </form>
    @if ($filters['avoid'] !== '')
        <p class="mt-3 text-sm text-[var(--muted)]">{{ $locale === 'en' ? 'Showing only dishes with confirmed allergen information.' : 'শুধু নিশ্চিত অ্যালার্জেন তথ্য থাকা পদ দেখানো হচ্ছে।' }}</p>
    @endif

    @forelse ($categories as $category)
        <h2 class="display mt-12 text-2xl font-semibold">{{ $locale === 'en' ? $category->name_en : $category->name_bn }}</h2>
        <ul class="mt-4 grid gap-4 sm:grid-cols-2">
            @foreach ($category->products as $product)
                <li>
                    <a href="{{ route('public.item', ['tenant' => $tenant->slug, 'product' => $product->id, 'branch' => $branch->slug]) }}" class="block h-full rounded-3xl bg-white p-5 ring-1 ring-[var(--line)] transition hover:shadow-md {{ $product->public_available ? '' : 'opacity-70' }}">
                        <span class="flex items-baseline justify-between gap-4">
                            <span class="display text-lg font-semibold">{{ $locale === 'en' ? $product->name_en : $product->name_bn }}</span>
                            <span class="font-semibold">{{ \App\Support\Money::of($product->public_price_minor)->format() }}</span>
                        </span>
                        <span class="mt-1 block text-sm text-[var(--muted)]">{{ $locale === 'en' ? $product->description_en : $product->description_bn }}</span>
                        <span class="mt-3 flex flex-wrap gap-1.5 text-xs">
                            @if ($product->spice_level > 0)<span class="rounded-full bg-red-50 px-2 py-0.5 font-medium text-red-800">{{ str_repeat('🌶', $product->spice_level) }}</span>@endif
                            @foreach ($product->dietary_tags ?? [] as $tag)<span class="rounded-full bg-green-50 px-2 py-0.5 font-medium text-green-900">{{ $tag }}</span>@endforeach
                            @if ($product->allergens_verified)
                                @foreach ($product->allergens ?? [] as $tag)<span class="rounded-full bg-amber-50 px-2 py-0.5 font-medium text-amber-900">{{ $locale === 'en' ? 'Contains' : 'আছে' }}: {{ $tag }}</span>@endforeach
                            @else
                                <span class="rounded-full bg-stone-100 px-2 py-0.5 font-medium text-stone-700">{{ $locale === 'en' ? 'Allergens not confirmed — ask staff' : 'অ্যালার্জেন নিশ্চিত নয় — কর্মীদের জিজ্ঞাসা করুন' }}</span>
                            @endif
                            @unless ($product->public_available)<span class="rounded-full bg-amber-100 px-2 py-0.5 font-semibold text-amber-900">{{ $locale === 'en' ? 'Unavailable today' : 'আজ নেই' }}</span>@endunless
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
    @empty
        <p class="mt-10 rounded-3xl bg-white p-6 text-[var(--muted)] ring-1 ring-[var(--line)]">{{ $locale === 'en' ? 'No dishes match those filters yet.' : 'এই ছাঁকনিতে কোনো পদ মেলেনি।' }}</p>
    @endforelse
</section>
@endsection
