<div class="rounded-2xl border border-neutral-200 bg-white p-8 shadow-sm">
    <h1 class="text-xl font-semibold">Staff sign in</h1>
    <p class="mt-1 text-sm text-neutral-500">Use your staff email and password.</p>

    <form wire:submit="login" class="mt-6 space-y-4">
        <div>
            <label for="email" class="text-sm font-medium">Email</label>
            <input id="email" type="email" wire:model="email" autocomplete="email"
                   class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 focus:border-blue-600 focus:outline-none">
            @error('email') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="password" class="text-sm font-medium">Password</label>
            <input id="password" type="password" wire:model="password" autocomplete="current-password"
                   class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 focus:border-blue-600 focus:outline-none">
            @error('password') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <button type="submit" class="w-full rounded-lg bg-blue-600 px-4 py-2.5 font-medium text-white hover:bg-blue-700">
            Sign in
        </button>
    </form>
</div>
