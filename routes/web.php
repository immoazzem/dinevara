<?php

use App\Models\Branch;
use App\Support\RedisHealthCheck;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/health', function (RedisHealthCheck $redis) {
    $database = true;

    try {
        DB::connection()->getPdo();
    } catch (Throwable) {
        $database = false;
    }

    return response()->json([
        'app' => 'dinevara',
        'database' => $database,
        'redis' => $redis->healthy(),
    ], $database ? 200 : 503);
});

Route::middleware(['auth', 'tenant.resolve', 'tenant.member'])
    ->get('/tenant/dashboard', function (TenantContext $context) {
        return response()->json([
            'tenant' => $context->get()?->slug,
            'branches' => Branch::query()->pluck('slug'),
        ]);
    });
