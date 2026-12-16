<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Tenancy mode
    |--------------------------------------------------------------------------
    |
    | "multi" resolves the tenant per request (header, session, membership).
    | "single" fixes the tenant from configuration for single-restaurant
    | deployments: resolution is pinned, tenant switching is disabled and
    | platform administration is hidden. Schema and tests stay identical.
    |
    */
    'mode' => env('TENANCY_MODE', 'multi'),

    'single_tenant_slug' => env('TENANCY_SINGLE_TENANT_SLUG'),
];
