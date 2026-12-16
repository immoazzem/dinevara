<?php

use App\Models\Branch;
use App\Models\Tenant;
use App\Support\RedisHealthCheck;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Facade;

/**
 * v3.1 requirement: Redis failure is actually tested, not assumed.
 * Core database writes must keep working and the health check must
 * degrade gracefully instead of throwing.
 */
test('core tenant writes succeed while redis is unreachable', function () {
    // Point Redis at a dead port and switch cache/queue to safe fallbacks,
    // mirroring the production degrade path (polling + paused queues).
    Config::set('database.redis.default.port', 6399);
    Config::set('database.redis.cache.port', 6399);
    Config::set('cache.default', 'array');
    Config::set('queue.default', 'sync');
    // Drop any already-resolved Redis connections AND the manager itself:
    // RedisManager snapshots its config at construction, so purging alone
    // keeps the old port when a real Redis is running (CI's main test job).
    app('redis')->purge();
    app()->forgetInstance('redis');
    Facade::clearResolvedInstance('redis');

    expect(app(RedisHealthCheck::class)->healthy())->toBeFalse();

    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);

    $branch = Branch::create(['name' => 'Main', 'slug' => 'main']);

    expect($branch->exists)->toBeTrue()
        ->and(Branch::query()->count())->toBe(1);

    $this->getJson('/health')
        ->assertOk()
        ->assertJsonPath('database', true)
        ->assertJsonPath('redis', false);
});
