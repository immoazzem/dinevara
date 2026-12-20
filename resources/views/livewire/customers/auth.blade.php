@php $bn = $locale !== 'en'; @endphp
<div class="mx-auto max-w-md">
    <header class="flex items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">{{ $bn ? ($tenant->name_bn ?? $tenant->name) : $tenant->name }}</h1>
            <p class="mt-1 text-sm opacity-70">{{ $bn ? 'আপনার অ্যাকাউন্টে লগইন করুন' : 'Log in to your account' }}</p>
        </div>
        <div class="flex overflow-hidden rounded-full border border-[var(--line)] text-sm">
            <button type="button" wire:click="setLocale('bn')" class="px-3 py-1.5 {{ $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">বাংলা</button>
            <button type="button" wire:click="setLocale('en')" class="px-3 py-1.5 {{ ! $bn ? 'bg-[var(--accent)] text-white' : 'bg-white' }}">EN</button>
        </div>
    </header>

    @if ($notice)
        <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">{{ $notice }}</div>
    @endif

    <div class="mt-6 rounded-2xl border border-[var(--line)] bg-white p-5">
        @if ($step === 'phone')
            <label class="block text-sm font-semibold" for="phone">{{ $bn ? 'মোবাইল নম্বর' : 'Mobile number' }}</label>
            <input id="phone" type="tel" wire:model="phone" placeholder="01XXXXXXXXX" class="mt-2 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
            <button type="button" wire:click="requestCode" class="mt-4 min-h-[44px] w-full rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">
                {{ $bn ? 'কোড পাঠান' : 'Send code' }}
            </button>
            <button type="button" wire:click="usePassword" class="mt-3 w-full text-sm font-medium underline">
                {{ $bn ? 'পাসওয়ার্ড দিয়ে লগইন করুন' : 'Log in with password' }}
            </button>
        @elseif ($step === 'otp')
            <p class="text-sm">{{ $bn ? 'আমরা একটি ৬ সংখ্যার কোড পাঠিয়েছি:' : 'We sent a 6-digit code to:' }} <strong>{{ $phone }}</strong></p>
            @if ($isNewCustomer)
                <label class="mt-4 block text-sm font-semibold" for="name">{{ $bn ? 'আপনার নাম' : 'Your name' }}</label>
                <input id="name" type="text" wire:model="name" class="mt-2 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
            @endif
            <label class="mt-4 block text-sm font-semibold" for="code">{{ $bn ? 'কোড' : 'Code' }}</label>
            <input id="code" type="text" inputmode="numeric" autocomplete="one-time-code" wire:model="code" class="mt-2 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2 tracking-widest">
            <button type="button" wire:click="verifyCode" class="mt-4 min-h-[44px] w-full rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">
                {{ $bn ? 'যাচাই করে লগইন করুন' : 'Verify and log in' }}
            </button>
            <button type="button" wire:click="useCode" class="mt-3 w-full text-sm font-medium underline">
                {{ $bn ? 'আবার কোড পাঠান' : 'Send a new code' }}
            </button>
        @else
            <label class="block text-sm font-semibold" for="phone2">{{ $bn ? 'মোবাইল নম্বর' : 'Mobile number' }}</label>
            <input id="phone2" type="tel" wire:model="phone" placeholder="01XXXXXXXXX" class="mt-2 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
            <label class="mt-4 block text-sm font-semibold" for="password">{{ $bn ? 'পাসওয়ার্ড' : 'Password' }}</label>
            <input id="password" type="password" wire:model="password" class="mt-2 min-h-[44px] w-full rounded-xl border border-[var(--line)] px-3 py-2">
            <button type="button" wire:click="loginWithPassword" class="mt-4 min-h-[44px] w-full rounded-xl bg-[var(--accent)] px-4 py-2 font-semibold text-white">
                {{ $bn ? 'লগইন করুন' : 'Log in' }}
            </button>
            <button type="button" wire:click="useCode" class="mt-3 w-full text-sm font-medium underline">
                {{ $bn ? 'কোড দিয়ে লগইন করুন' : 'Log in with a code' }}
            </button>
        @endif
    </div>
</div>
