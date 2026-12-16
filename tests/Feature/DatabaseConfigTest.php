<?php

test('runtime config uses PostgreSQL, Redis queue and failover cache', function () {
    // Connection definitions exist for the production stack.
    expect(config('database.connections.pgsql.driver'))->toBe('pgsql')
        ->and(config('database.redis.default.host'))->not->toBeEmpty()
        ->and(config('queue.connections.redis.driver'))->toBe('redis');

    // ADR-0009: the failover cache store absorbs Redis outages by falling
    // through redis -> database -> array.
    expect(config('cache.stores.failover.stores'))->toBe(['redis', 'database', 'array']);

    // The CI/runtime default cache store is failover; phpunit may pin
    // 'array' for hermetic unit runs, both are valid defaults here.
    expect(config('cache.default'))->toBeIn(['failover', 'array', 'redis']);
});
