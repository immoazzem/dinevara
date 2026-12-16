<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Models\TenantSetting;

/**
 * Typed settings service over tenant_settings (spec 7.2): branch value
 * wins over tenant-wide value; uniqueness per (tenant, branch, key) is
 * enforced here.
 */
class TenantSettings
{
    public function __construct(private readonly TenantContext $context) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $tenant = $this->context->get();
        if (! $tenant) {
            return $default;
        }

        $branchId = $this->context->branch()?->id;

        $setting = TenantSetting::query()
            ->where('key', $key)
            ->where(function ($q) use ($branchId) {
                $q->whereNull('branch_id');
                if ($branchId) {
                    $q->orWhere('branch_id', $branchId);
                }
            })
            ->orderByRaw('branch_id IS NULL') // branch-specific rows first
            ->first();

        if (! $setting) {
            return $default;
        }

        /** @var mixed $value */
        $value = $setting->value;

        return is_array($value) && array_key_exists('v', $value) ? $value['v'] : $value;
    }

    public function set(string $key, mixed $value, ?int $branchId = null): void
    {
        $tenant = $this->context->get();
        if (! $tenant) {
            return;
        }

        TenantSetting::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'branch_id' => $branchId, 'key' => $key],
            ['value' => ['v' => $value]],
        );
    }
}
