<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Support\RedisHealthCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Facade;

/**
 * Runtime Redis outage behaviour (ADR-0009).
 *
 * The intended runtime configuration is used as-is: cache = failover
 * (redis -> database -> array), sessions = database, queue = redis.
 * The test simulates an unexpected Redis outage by pointing Redis at a
 * dead port WITHOUT switching cache/session/queue drivers to fallbacks —
 * the failover cache store must absorb the outage automatically.
 * Queue jobs pause during the outage (Horizon retries on recovery);
 * that limitation is documented, not hidden.
 */
function simulateRedisOutage(): void
{
    Config::set('database.redis.default.port', 6399);
    Config::set('database.redis.cache.port', 6399);
    // RedisManager snapshots its config at construction; reset it so the
    // dead port applies even when a real Redis is running (CI main job).
    app('redis')->purge();
    app()->forgetInstance('redis');
    Facade::clearResolvedInstance('redis');
    app('cache')->forgetDriver('redis');
    app('cache')->forgetDriver('failover');
}

function simulateRedisRecovery(): void
{
    Config::set('database.redis.default.port', (int) env('REDIS_PORT', 6379));
    Config::set('database.redis.cache.port', (int) env('REDIS_PORT', 6379));
    app('redis')->purge();
    app()->forgetInstance('redis');
    Facade::clearResolvedInstance('redis');
    app('cache')->forgetDriver('redis');
    app('cache')->forgetDriver('failover');
}

test('cache failover absorbs an unexpected redis outage without config changes', function () {
    Config::set('cache.default', 'failover');
    simulateRedisOutage();

    expect(app(RedisHealthCheck::class)->healthy())->toBeFalse();

    // Cache keeps working through the failover store (database/array).
    Cache::put('outage.probe', 'alive', 60);
    expect(Cache::get('outage.probe'))->toBe('alive');

    // Core tenant writes still succeed and stay tenant-scoped.
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);
    $branch = Branch::create(['name' => 'Main', 'slug' => 'main']);

    expect($branch->exists)->toBeTrue()
        ->and(Branch::query()->count())->toBe(1);

    // The health endpoint reports Redis down without failing.
    $this->getJson('/health')
        ->assertOk()
        ->assertJsonPath('redis', false)
        ->assertJsonPath('database', true);
});

test('redis recovery restores service through the failover store', function () {
    Config::set('cache.default', 'failover');
    simulateRedisOutage();
    expect(app(RedisHealthCheck::class)->healthy())->toBeFalse();

    simulateRedisRecovery();

    // In CI's no-Redis job there is nothing to recover to; failover keeps
    // serving cache either way, and where Redis exists it reports healthy.
    Cache::put('recovery.probe', 'ok', 60);
    expect(Cache::get('recovery.probe'))->toBe('ok');

    if (env('REDIS_AVAILABLE')) {
        expect(app(RedisHealthCheck::class)->healthy())->toBeTrue();
    }
});
