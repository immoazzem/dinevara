<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Redis is an accelerator in Dinevara, never a single point of failure:
 * core POS writes go to PostgreSQL, queues pause safely, and realtime
 * falls back to polling. This check must never throw.
 */
class RedisHealthCheck
{
    public function healthy(): bool
    {
        try {
            return Redis::connection()->ping() === true
                || strtoupper((string) Redis::connection()->ping()) === 'PONG';
        } catch (Throwable) {
            return false;
        }
    }
}
