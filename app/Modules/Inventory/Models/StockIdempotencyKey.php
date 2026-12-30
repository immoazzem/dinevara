<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenant-scoped idempotency registry row (plan 10.5): one key,
 * one stock action, one payload hash — across receipts,
 * movements, expiry write-offs, shortage resolutions and serve
 * deductions alike.
 *
 * @property string $action
 * @property string $payload_hash
 */
class StockIdempotencyKey extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'idempotency_key', 'action', 'payload_hash', 'outcome'];
}
