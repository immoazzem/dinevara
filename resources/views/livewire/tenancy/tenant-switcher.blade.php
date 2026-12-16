<div class="rounded-2xl border border-neutral-200 bg-white p-8 shadow-sm">
    <h1 class="text-xl font-semibold">Switch restaurant</h1>
    <p class="mt-1 text-sm text-neutral-500">You can work in these restaurants.</p>

    <div class="mt-6 space-y-2">
        @foreach ($tenants as $tenant)
            <button wire:click="switchTo({{ $tenant->id }})"
                    class="flex w-full items-center justify-between rounded-lg border border-neutral-200 px-4 py-3 text-left hover:border-blue-600">
                <span class="font-medium">{{ $tenant->name }}</span>
                @if ($tenant->id === $currentTenantId)
                    <span class="text-sm text-blue-600">Current</span>
                @endif
            </button>
        @endforeach
    </div>
</div>
