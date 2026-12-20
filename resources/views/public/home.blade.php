@extends('public.layout')

@section('content')
@php
    $hero = $sections['hero'] ?? [];
    $heroMedia = isset($hero['media_id'], $media[$hero['media_id']]) ? $media[$hero['media_id']] : null;
    $about = $sections['about'] ?? [];
    $aboutMedia = isset($about['media_id'], $media[$about['media_id']]) ? $media[$about['media_id']] : null;
    $visit = $sections['visit'] ?? [];
@endphp

{{-- Hero --}}
<section class="relative overflow-hidden bg-stone-900 text-white">
    @if ($heroMedia)
        <img src="{{ $heroMedia->url('large') }}" srcset="{{ $heroMedia->srcset() }}" sizes="100vw"
             alt="{{ $heroMedia->alt($locale) }}" class="absolute inset-0 h-full w-full object-cover opacity-55" fetchpriority="high">
    @endif
    <div class="relative mx-auto flex min-h-[70vh] max-w-6xl flex-col justify-end px-4 pb-14 pt-24 sm:px-6">
        <h1 class="display max-w-3xl text-4xl font-semibold leading-tight sm:text-6xl">{{ $hero['headline'] ?? ($locale === 'en' ? 'Dhaka’s beloved kacchi, cooked slow.' : 'ঢাকার প্রিয় কাচ্চি, ধীরে রান্না করা।') }}</h1>
        <p class="mt-4 max-w-2xl text-lg text-white/90">{{ $hero['subheadline'] ?? ($locale === 'en' ? 'Authentic Bangladeshi recipes, fresh every day.' : 'খাঁটি বাংলাদেশি রেসিপি, প্রতিদিন তাজা।') }}</p>
        <div class="mt-8 flex flex-wrap gap-3">
            <a href="{{ route('public.menu', ['tenant' => $tenant->slug, 'branch' => $branch->slug]) }}" class="btn-primary rounded-full px-6 py-3 font-semibold">{{ $hero['cta_label'] ?? ($locale === 'en' ? 'See the menu' : 'মেনু দেখুন') }}</a>
            <a href="#visit" class="rounded-full bg-white/15 px-6 py-3 font-semibold backdrop-blur hover:bg-white/25">{{ $locale === 'en' ? 'Find us' : 'ঠিকানা দেখুন' }}</a>
        </div>
    </div>
</section>

{{-- Today strip --}}
@if (! empty($sections['today']['text'] ?? null))
    <section aria-label="{{ $locale === 'en' ? 'Today' : 'আজ' }}" class="border-b border-[var(--line)] bg-white">
        <div class="mx-auto flex max-w-6xl flex-wrap items-center gap-x-6 gap-y-1 px-4 py-3 text-sm sm:px-6">
            <span class="font-semibold text-[var(--accent)]">{{ $locale === 'en' ? 'Today' : 'আজ' }}</span>
            <span>{{ $sections['today']['text'] }}</span>
            @if (! empty($sections['today']['hours'] ?? null))
                <span class="text-[var(--muted)]">{{ $sections['today']['hours'] }}</span>
            @endif
        </div>
    </section>
@endif

{{-- Highlights --}}
@if (! empty($sections['highlights']['items'] ?? null))
    <section class="mx-auto max-w-6xl px-4 py-14 sm:px-6" aria-labelledby="highlights-heading">
        <h2 id="highlights-heading" class="display text-3xl font-semibold">{{ $sections['highlights']['heading'] ?? ($locale === 'en' ? 'House favourites' : 'ঘরের প্রিয় পদ') }}</h2>
        <div class="mt-8 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($sections['highlights']['items'] as $item)
                @php $m = isset($item['media_id'], $media[$item['media_id']]) ? $media[$item['media_id']] : null; @endphp
                <article class="overflow-hidden rounded-3xl bg-white shadow-sm ring-1 ring-[var(--line)]">
                    @if ($m)
                        <img src="{{ $m->url('medium') }}" srcset="{{ $m->srcset() }}" sizes="(min-width:1024px) 33vw, 100vw" alt="{{ $m->alt($locale) }}" class="aspect-[4/3] w-full object-cover" loading="lazy">
                    @endif
                    <div class="p-5">
                        <h3 class="display text-xl font-semibold">{{ $item['title'] ?? '' }}</h3>
                        <p class="mt-2 text-[var(--muted)]">{{ $item['text'] ?? '' }}</p>
                    </div>
                </article>
            @endforeach
        </div>
    </section>
@endif

{{-- Menu preview (live POS pricing) --}}
<section class="bg-white" aria-labelledby="menu-preview-heading">
    <div class="mx-auto max-w-6xl px-4 py-14 sm:px-6">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <h2 id="menu-preview-heading" class="display text-3xl font-semibold">{{ $locale === 'en' ? 'From the menu' : 'মেনু থেকে' }}</h2>
            <a href="{{ route('public.menu', ['tenant' => $tenant->slug, 'branch' => $branch->slug]) }}" class="font-semibold text-[var(--accent)] underline-offset-4 hover:underline">{{ $locale === 'en' ? 'Full menu →' : 'পুরো মেনু →' }}</a>
        </div>
        @foreach ($menuPreview as $category)
            <h3 class="mt-8 text-sm font-semibold uppercase tracking-wider text-[var(--muted)]">{{ $locale === 'en' ? $category->name_en : $category->name_bn }}</h3>
            <ul class="mt-3 divide-y divide-[var(--line)]">
                @foreach ($category->products->take(4) as $product)
                    <li class="flex items-baseline justify-between gap-4 py-3">
                        <a href="{{ route('public.item', ['tenant' => $tenant->slug, 'product' => $product->id, 'branch' => $branch->slug]) }}" class="font-medium hover:underline">
                            {{ $locale === 'en' ? $product->name_en : $product->name_bn }}
                            @unless ($product->public_available)
                                <span class="ml-2 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">{{ $locale === 'en' ? 'Unavailable today' : 'আজ নেই' }}</span>
                            @endunless
                        </a>
                        <span class="font-semibold">{{ \App\Support\Money::of($product->public_price_minor)->format() }}</span>
                    </li>
                @endforeach
            </ul>
        @endforeach
    </div>
</section>

{{-- Offers --}}
@if (! empty($sections['offers']['items'] ?? null))
    <section class="mx-auto max-w-6xl px-4 py-14 sm:px-6" aria-labelledby="offers-heading">
        <h2 id="offers-heading" class="display text-3xl font-semibold">{{ $sections['offers']['heading'] ?? ($locale === 'en' ? 'Offers' : 'অফার') }}</h2>
        <div class="mt-6 grid gap-4 sm:grid-cols-2">
            @foreach ($sections['offers']['items'] as $offer)
                <article class="rounded-3xl bg-[var(--accent)] p-6 text-white">
                    <h3 class="display text-xl font-semibold">{{ $offer['title'] ?? '' }}</h3>
                    <p class="mt-1 text-white/85">{{ $offer['text'] ?? '' }}</p>
                </article>
            @endforeach
        </div>
    </section>
@endif

{{-- About --}}
@if (! empty($about['body'] ?? null))
    <section class="mx-auto max-w-6xl px-4 py-14 sm:px-6" aria-labelledby="about-heading">
        <div class="grid items-center gap-8 lg:grid-cols-2">
            <div>
                <h2 id="about-heading" class="display text-3xl font-semibold">{{ $about['heading'] ?? ($locale === 'en' ? 'Our story' : 'আমাদের গল্প') }}</h2>
                <p class="mt-4 text-lg leading-relaxed text-[var(--muted)]">{{ $about['body'] }}</p>
            </div>
            @if ($aboutMedia)
                <img src="{{ $aboutMedia->url('large') }}" srcset="{{ $aboutMedia->srcset() }}" sizes="(min-width:1024px) 50vw, 100vw" alt="{{ $aboutMedia->alt($locale) }}" class="aspect-[4/3] w-full rounded-3xl object-cover" loading="lazy">
            @endif
        </div>
    </section>
@endif

{{-- Gallery --}}
@if (! empty($sections['gallery']['media_ids'] ?? null))
    <section class="bg-white" aria-labelledby="gallery-heading">
        <div class="mx-auto max-w-6xl px-4 py-14 sm:px-6">
            <h2 id="gallery-heading" class="display text-3xl font-semibold">{{ $sections['gallery']['heading'] ?? ($locale === 'en' ? 'Gallery' : 'গ্যালারি') }}</h2>
            <div class="mt-8 grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                @foreach ($sections['gallery']['media_ids'] as $mediaId)
                    @php $m = $media[$mediaId] ?? null; @endphp
                    @if ($m)
                        <img src="{{ $m->url('medium') }}" srcset="{{ $m->srcset() }}" sizes="(min-width:1024px) 25vw, 50vw" alt="{{ $m->alt($locale) }}" class="aspect-square w-full rounded-2xl object-cover" loading="lazy">
                    @endif
                @endforeach
            </div>
        </div>
    </section>
@endif

{{-- Verified customer reviews (P2C-04) --}}
@if (! empty($reviews) && $reviews->isNotEmpty())
<section id="reviews" class="mx-auto max-w-6xl px-4 py-14 sm:px-6" aria-labelledby="reviews-heading">
    <h2 id="reviews-heading" class="display text-3xl font-semibold">{{ $locale === 'en' ? 'What our guests say' : 'অতিথিরা যা বলছেন' }}</h2>
    @if ($averageRating)
        <p class="mt-2 text-lg">{{ number_format((float) $averageRating, 1) }} / 5 · {{ $locale === 'en' ? 'from verified orders' : 'যাচাইকৃত অর্ডার থেকে' }}</p>
    @endif
    <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($reviews as $review)
            <article class="rounded-2xl border border-[var(--line)] bg-white p-5">
                <p class="font-semibold">{{ str_repeat('★', $review->rating) }}{{ str_repeat('☆', 5 - $review->rating) }}</p>
                @if ($review->body)<p class="mt-2">{{ $review->body }}</p>@endif
                <p class="mt-3 text-sm opacity-70">{{ $review->customer?->name ?? ($locale === 'en' ? 'Verified guest' : 'যাচাইকৃত অতিথি') }} · {{ $review->created_at->format('d M Y') }}</p>
            </article>
        @endforeach
    </div>
</section>
@endif

{{-- Visit --}}
<section id="visit" class="mx-auto max-w-6xl px-4 py-14 sm:px-6" aria-labelledby="visit-heading">
    <h2 id="visit-heading" class="display text-3xl font-semibold">{{ $visit['heading'] ?? ($locale === 'en' ? 'Visit us' : 'আসুন') }}</h2>
    <div class="mt-6 grid gap-8 sm:grid-cols-2">
        <div class="space-y-3 text-lg">
            @if (! empty($visit['address'] ?? null))<p>{{ $visit['address'] }}</p>@endif
            @if (! empty($visit['phone'] ?? null))<p><a class="font-semibold text-[var(--accent)]" href="tel:{{ $visit['phone'] }}">{{ $visit['phone'] }}</a></p>@endif
            @if (! empty($visit['map_url'] ?? null))<p><a class="underline underline-offset-4" href="{{ $visit['map_url'] }}" rel="noopener" target="_blank">{{ $locale === 'en' ? 'Open in Maps' : 'ম্যাপে দেখুন' }}</a></p>@endif
        </div>
        @if (! empty($visit['hours'] ?? null))
            <div>
                <h3 class="font-semibold">{{ $locale === 'en' ? 'Opening hours' : 'খোলার সময়' }}</h3>
                <ul class="mt-3 space-y-1 text-[var(--muted)]">
                    @foreach ($visit['hours'] as $row)
                        <li class="flex justify-between gap-6 border-b border-[var(--line)] py-1"><span>{{ $row['day'] ?? '' }}</span><span>{{ $row['time'] ?? '' }}</span></li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
</section>
@endsection
