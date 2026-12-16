<div class="rounded-2xl border border-neutral-200 bg-white p-8 shadow-sm">
    <h1 class="text-xl font-semibold">Switch staff</h1>
    <p class="mt-1 text-sm text-neutral-500">Choose your name and enter your PIN.</p>

    <form wire:submit="switch" class="mt-6 space-y-4">
        <div>
            <label for="membership" class="text-sm font-medium">Staff member</label>
            <select id="membership" wire:model="membershipId"
                    class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 focus:border-blue-600 focus:outline-none">
                <option value="">Select…</option>
                @foreach ($memberships as $membership)
                    <option value="{{ $membership->id }}">{{ $membership->user->name }} ({{ $membership->role }})</option>
                @endforeach
            </select>
            @error('membershipId') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="pin" class="text-sm font-medium">PIN</label>
            <input id="pin" type="password" inputmode="numeric" wire:model="pin" autocomplete="off"
                   class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 tracking-widest focus:border-blue-600 focus:outline-none">
            @error('pin') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <button type="submit" class="w-full rounded-lg bg-blue-600 px-4 py-2.5 font-medium text-white hover:bg-blue-700">
            Switch
        </button>
    </form>
</div>
