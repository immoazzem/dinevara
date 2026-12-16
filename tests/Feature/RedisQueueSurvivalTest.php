<?php

use App\Support\Jobs\OutageProbeJob;
use App\Support\Models\DomainEventOutbox;
use App\Support\OutboxRecorder;
use App\Support\RedisHealthCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Queue;

/**
 * Queue survival across a Redis outage (Phase 1 verification correction).
 *
 * What this proves, with a real Redis (CI main job):
 *  1. A job queued before the outage is still in Redis during the outage
 *     and has NOT run.
 *  2. Dispatching during the outage fails loudly (exception), never
 *     silently pretending success.
 *  3. After recovery the pre-outage job processes exactly once.
 *  4. Domain events recorded in the DB outbox during the outage dispatch
 *     after recovery.
 *
 * What it does NOT prove: delivery if Redis loses its data (no AOF/RDB
 * persistence configured in CI). Guaranteed delivery is therefore not
 * claimed; production Redis must run with persistence enabled.
 */
function queueTestRedisReset(int $port): void
{
    Config::set('database.redis.default.port', $port);
    Config::set('database.redis.cache.port', $port);
    app('redis')->purge();
    app()->forgetInstance('redis');
    Facade::clearResolvedInstance('redis');
    // The queue manager caches its Redis connection too; without this the
    // "outage" dispatch would reuse the pre-outage connection.
    app()->forgetInstance('queue');
    Facade::clearResolvedInstance('queue');
}

test('queued work survives a redis outage and processes once after recovery', function () {
    if (! env('REDIS_AVAILABLE') || ! app(RedisHealthCheck::class)->healthy()) {
        $this->markTestSkipped('Requires a real Redis (CI main job sets REDIS_AVAILABLE=1).');
    }

    Config::set('queue.default', 'redis');
    $probeKey = 'outage.probe.'.uniqid();
    $queueName = 'outage-probe-'.uniqid();
    Cache::store('database')->forget($probeKey);

    // 1. Queue work while Redis is healthy; no worker running yet.
    OutageProbeJob::dispatch($probeKey)->onQueue($queueName);
    expect(Queue::connection('redis')->size($queueName))->toBe(1)
        ->and(Cache::store('database')->get($probeKey))->toBeNull();

    // 2. Outage: Redis unreachable. Dispatch must fail loudly.
    queueTestRedisReset(6399);
    expect(app(RedisHealthCheck::class)->healthy())->toBeFalse();

    $dispatchFailed = false;
    try {
        OutageProbeJob::dispatch($probeKey.'.during-outage')->onQueue($queueName);
    } catch (Throwable) {
        $dispatchFailed = true;
    }
    expect($dispatchFailed)->toBeTrue('Dispatch during outage must throw, not silently drop');

    // Outbox events recorded during the outage wait safely in the DB.
    app(OutboxRecorder::class)->record('test.outage_event', 'probe', $probeKey, []);

    // 3. Recovery: the pre-outage job processes exactly once.
    queueTestRedisReset((int) env('REDIS_PORT', 6379));
    expect(app(RedisHealthCheck::class)->healthy())->toBeTrue();

    Artisan::call('queue:work', ['connection' => 'redis', '--once' => true, '--queue' => $queueName]);
    expect(Cache::store('database')->get($probeKey))->toBe(1);

    // A second worker pass finds nothing left to run for this probe.
    Artisan::call('queue:work', ['connection' => 'redis', '--once' => true, '--queue' => $queueName]);
    expect(Cache::store('database')->get($probeKey))->toBe(1);

    // 4. The outbox event recorded during the outage dispatches now.
    Artisan::call('outbox:relay');
    expect(DomainEventOutbox::query()
        ->where('event_type', 'test.outage_event')
        ->where('status', 'dispatched')
        ->exists())->toBeTrue();
});
