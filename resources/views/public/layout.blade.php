<!DOCTYPE html>
<html lang="{{ $locale === 'en' ? 'en' : 'bn' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php
        $hero = $sections['hero'] ?? [];
        $siteName = $locale === 'en' ? $tenant->name : ($hero['site_name_bn'] ?? $tenant->name);
        $metaDescription = $hero['subheadline'] ?? ($locale === 'en' ? 'Fresh, authentic Bangladeshi cooking in Dhaka.' : 'ঢাকায় খাঁটি বাংলাদেশি রান্না।');
        $ogMedia = isset($hero['media_id'], $media[$hero['media_id']]) ? $media[$hero['media_id']] : null;
    @endphp
    <title>@yield('title', $siteName) · {{ $tenant->name }}</title>
    <meta name="description" content="{{ $metaDescription }}">
    <meta property="og:type" content="restaurant">
    <meta property="og:title" content="{{ $siteName }}">
    <meta property="og:description" content="{{ $metaDescription }}">
    @if ($ogMedia)
        <meta property="og:image" content="{{ $ogMedia->url('large') }}">
    @endif
    <meta name="theme-color" content="#14532d">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,500;9..144,600&display=swap" rel="stylesheet">
    <style>
        :root { --ink:#1c1917; --muted:#57534e; --accent:#14532d; --accent-ink:#ffffff; --surface:#ffffff; --wash:#faf8f4; --line:#e7e2d9; }
        body { font-family:'Hind Siliguri',system-ui,sans-serif; color:var(--ink); background:var(--wash); }
        .display { font-family:'Fraunces','Hind Siliguri',serif; letter-spacing:-0.01em; }
        a:focus-visible, button:focus-visible, input:focus-visible, select:focus-visible { outline:3px solid #b45309; outline-offset:2px; border-radius:6px; }
        .skip-link { position:absolute; left:-9999px; top:0; background:var(--ink); color:#fff; padding:.6rem 1rem; z-index:50; }
        .skip-link:focus { left:0; }
        .btn-primary { background:var(--accent); color:var(--accent-ink); }
        .btn-primary:hover { background:#166534; }
        .chip[aria-pressed="true"] { background:var(--accent); color:#fff; border-color:var(--accent); }
        @media (prefers-reduced-motion: reduce) { * { transition:none !important; animation:none !important; } }
    </style>
    <script type="application/ld+json">
    {!! json_encode([
        '@context' => 'https://schema.org',
        '@type' => 'Restaurant',
        'name' => $tenant->name,
        'servesCuisine' => 'Bangladeshi',
        'priceRange' => '৳৳',
        'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Dhaka', 'addressCountry' => 'BD'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}
    </script>
</head>
<body class="antialiased">
<a class="skip-link" href="#main">{{ $locale === 'en' ? 'Skip to content' : 'মূল অংশে যান' }}</a>

<header class="sticky top-0 z-40 border-b border-[var(--line)] bg-white/90 backdrop-blur">
    <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-3 sm:px-6">
        <a href="{{ route('public.home', ['tenant' => $tenant->slug, 'branch' => $branch->slug]) }}" class="display text-xl font-semibold sm:text-2xl">{{ $siteName }}</a>
        <nav aria-label="{{ $locale === 'en' ? 'Main' : 'প্রধান' }}" class="flex items-center gap-2 text-sm sm:gap-4 sm:text-base">
            <a class="rounded-lg px-2 py-1 hover:bg-stone-100" href="{{ route('public.menu', ['tenant' => $tenant->slug, 'branch' => $branch->slug]) }}">{{ $locale === 'en' ? 'Menu' : 'মেনু' }}</a>
            <a class="rounded-lg px-2 py-1 hover:bg-stone-100" href="{{ route('public.home', ['tenant' => $tenant->slug, 'branch' => $branch->slug]) }}#visit">{{ $locale === 'en' ? 'Visit us' : 'ঠিকানা' }}</a>
            <span class="ml-1 inline-flex overflow-hidden rounded-full border border-[var(--line)]" role="group" aria-label="Language / ভাষা">
                <a href="{{ request()->fullUrlWithQuery(['lang' => 'bn']) }}" @if ($locale === 'bn') aria-current="true" @endif class="px-3 py-1 {{ $locale === 'bn' ? 'btn-primary' : 'bg-white' }}">বাংলা</a>
                <a href="{{ request()->fullUrlWithQuery(['lang' => 'en']) }}" @if ($locale === 'en') aria-current="true" @endif class="px-3 py-1 {{ $locale === 'en' ? 'btn-primary' : 'bg-white' }}">EN</a>
            </span>
        </nav>
    </div>
</header>

@if (! empty($preview))
    <div class="bg-amber-400 px-4 py-2 text-center text-sm font-semibold text-amber-950" role="status">{{ $locale === 'en' ? 'Preview — these changes are not published yet.' : 'প্রিভিউ — এই পরিবর্তনগুলো এখনো প্রকাশিত হয়নি।' }}</div>
@endif

<main id="main">
    @yield('content')
</main>

<footer class="border-t border-[var(--line)] bg-white pb-24 sm:pb-10">
    <div class="mx-auto max-w-6xl px-4 py-10 text-sm text-[var(--muted)] sm:px-6">
        <p class="display text-lg text-[var(--ink)]">{{ $siteName }}</p>
        <p class="mt-2">{{ $locale === 'en' ? 'Powered by Dinevara — menu prices and availability update live from our kitchen.' : 'Dinevara দ্বারা পরিচালিত — মেনুর দাম ও প্রাপ্যতা রান্নাঘর থেকে সরাসরি হালনাগাদ হয়।' }}</p>
    </div>
</footer>

<div class="fixed inset-x-0 bottom-0 z-40 border-t border-[var(--line)] bg-white/95 p-3 backdrop-blur sm:hidden">
    <div class="flex gap-2">
        <a href="{{ route('public.menu', ['tenant' => $tenant->slug, 'branch' => $branch->slug]) }}" class="btn-primary flex-1 rounded-xl px-4 py-3 text-center font-semibold">{{ $locale === 'en' ? 'View menu' : 'মেনু দেখুন' }}</a>
        @if (! empty($sections['visit']['phone'] ?? null))
            <a href="tel:{{ $sections['visit']['phone'] }}" class="flex-1 rounded-xl border border-[var(--line)] px-4 py-3 text-center font-semibold">{{ $locale === 'en' ? 'Call us' : 'কল করুন' }}</a>
        @endif
    </div>
</div>
</body>
</html>
