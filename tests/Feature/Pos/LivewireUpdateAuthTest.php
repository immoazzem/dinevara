<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use Database\Seeders\ScreenshotSeeder;

test('livewire update requests resolve tenant membership (no 403 after first interaction)', function () {
    $this->seed(ScreenshotSeeder::class);
    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    $this->actingAs($owner);

    $page = $this->get('/staff/pos-screen')->assertOk();
    preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
    expect($matches)->not->toBeEmpty();
    $snapshot = html_entity_decode($matches[1], ENT_QUOTES);

    // Every seeded branch has a T3; only dhaka-darbar/main has
    // the active session this test selects. An unscoped,
    // unordered pick can return another branch's free T3
    // depending on PostgreSQL row order in a full suite.
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    $branch = Branch::withoutTenantScope()->where('tenant_id', $tenant->id)->where('slug', 'main')->firstOrFail();
    $table = DiningTable::withoutTenantScope()
        ->where('tenant_id', $tenant->id)->where('branch_id', $branch->id)
        ->where('name', 'T3')->orderBy('id')->firstOrFail();

    $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson('/livewire/update', [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => new stdClass,
            'calls' => [['method' => 'selectTable', 'params' => [$table->id]]],
        ]],
    ]);

    $response->assertOk();
    expect($response->getContent())->toContain('Current order')
        ->and($response->getContent())->toContain('Mutton Kacchi Biryani'); // menu survives the update (branch context restored)
});
