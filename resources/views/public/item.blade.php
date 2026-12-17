@extends('public.layout')

@section('title', $locale === 'en' ? $product->name_en : $product->name_bn)

@section('content')
<section class="mx-auto max-w-3xl px-4 py-10 sm:px-6">
    <a href="{{ route('public.menu', ['tenant' => $tenant->slug, 'branch' => $branch->slug]) }}" class="font-semibold text-[var(--accent)] underline-offset-4 hover:underline">← {{ $locale === 'en' ? 'Back to menu' : 'মেনুতে ফিরুন' }}</a>

    <h1 class="display mt-4 text-4xl font-semibold">{{ $locale === 'en' ? $product->name_en : $product->name_bn }}</h1>
    <p class="mt-2 text-[var(--muted)]">{{ $locale === 'en' ? $product->name_bn : $product->name_en }} · {{ $locale === 'en' ? $product->category->name_en : $product->category->name_bn }}</p>

    <p class="mt-6 text-3xl font-semibold">{{ \App\Support\Money::of($price)->format() }}
        @unless ($available)
            <span class="ml-2 align-middle rounded-full bg-amber-100 px-3 py-1 text-sm font-semibold text-amber-900">{{ $locale === 'en' ? 'Unavailable today' : 'আজ নেই' }}</span>
        @endunless
    </p>

    <p class="mt-4 text-lg leading-relaxed">{{ $locale === 'en' ? $product->description_en : $product->description_bn }}</p>

    <dl class="mt-8 grid gap-4 rounded-3xl bg-white p-6 ring-1 ring-[var(--line)] sm:grid-cols-3">
        <div>
            <dt class="text-sm font-semibold text-[var(--muted)]">{{ $locale === 'en' ? 'Spice' : 'ঝাল' }}</dt>
            <dd class="mt-1">{{ $product->spice_level > 0 ? str_repeat('🌶', $product->spice_level) : ($locale === 'en' ? 'None' : 'নেই') }}</dd>
        </div>
        <div>
            <dt class="text-sm font-semibold text-[var(--muted)]">{{ $locale === 'en' ? 'Dietary' : 'খাদ্য ধরন' }}</dt>
            <dd class="mt-1">{{ implode(', ', $product->dietary_tags ?? []) ?: '—' }}</dd>
        </div>
        <div>
            <dt class="text-sm font-semibold text-[var(--muted)]">{{ $locale === 'en' ? 'Allergens' : 'অ্যালার্জেন' }}</dt>
            <dd class="mt-1">
                @if (! $product->allergens_verified)
                    <span class="font-medium text-amber-900">{{ $locale === 'en' ? 'Not confirmed — please ask our staff before ordering.' : 'নিশ্চিত নয় — অর্ডারের আগে কর্মীদের জিজ্ঞাসা করুন।' }}</span>
                @elseif (! empty($product->allergens))
                    {{ implode(', ', $product->allergens) }}
                @else
                    {{ $locale === 'en' ? 'No listed allergens' : 'তালিকাভুক্ত অ্যালার্জেন নেই' }}
                @endif
            </dd>
        </div>
        @if ($product->prep_minutes)
            <div>
                <dt class="text-sm font-semibold text-[var(--muted)]">{{ $locale === 'en' ? 'Prep time' : 'রান্নার সময়' }}</dt>
                <dd class="mt-1">{{ $product->prep_minutes }} {{ $locale === 'en' ? 'min' : 'মিনিট' }}</dd>
            </div>
        @endif
    </dl>

    @php $groups = $product->modifierGroups->merge($product->category->modifierGroups)->unique('id'); @endphp
    @if ($groups->isNotEmpty())
        <h2 class="display mt-10 text-2xl font-semibold">{{ $locale === 'en' ? 'Make it yours' : 'নিজের মতো সাজান' }}</h2>
        @foreach ($groups as $group)
            <h3 class="mt-5 font-semibold">{{ $locale === 'en' ? $group->name_en : $group->name_bn }}@if ($group->is_required) <span class="text-sm text-[var(--muted)]">({{ $locale === 'en' ? 'required' : 'আবশ্যক' }})</span>@endif</h3>
            <ul class="mt-2 divide-y divide-[var(--line)] rounded-3xl bg-white px-5 ring-1 ring-[var(--line)]">
                @foreach ($group->modifiers as $modifier)
                    <li class="flex items-baseline justify-between gap-4 py-3">
                        <span>{{ $locale === 'en' ? $modifier->name_en : $modifier->name_bn }}@unless ($modifier->is_available) <span class="text-sm text-amber-800">({{ $locale === 'en' ? 'unavailable' : 'নেই' }})</span>@endunless</span>
                        <span class="font-medium">{{ $modifier->price_delta_minor > 0 ? '+'.\App\Support\Money::of($modifier->price_delta_minor)->format() : ($locale === 'en' ? 'Free' : 'ফ্রি') }}</span>
                    </li>
                @endforeach
            </ul>
        @endforeach
    @endif
</section>
@endsection
