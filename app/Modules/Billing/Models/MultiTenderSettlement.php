<?php

namespace App\Modules\Billing\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Append-only multi-tender settlement identity (P3-04c): binds
 * the tenant idempotency key to a canonical payload hash and
 * the exact payment/credit rows created, so replay returns the
 * original settlement and subset/alias payloads conflict.
 *
 * @property int $branch_id
 * @property int $invoice_id
 * @property int|null $actor_membership_id
 * @property string $idempotency_key
 * @property string $payload_hash
 * @property int $applied_minor
 * @property int $change_minor
 * @property int $balance_after_minor
 * @property list<int> $payment_ids
 * @property list<int> $credit_entry_ids
 */
class MultiTenderSettlement extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'invoice_id', 'actor_membership_id',
        'idempotency_key', 'payload_hash', 'applied_minor', 'change_minor',
        'balance_after_minor', 'payment_ids', 'credit_entry_ids',
    ];

    protected function casts(): array
    {
        return [
            'applied_minor' => 'integer',
            'change_minor' => 'integer',
            'balance_after_minor' => 'integer',
            'payment_ids' => 'array',
            'credit_entry_ids' => 'array',
        ];
    }

    /** Append-only evidence; migration 000040 trigger mirrors this for bulk writes. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Multi-tender settlements are append-only.'));
        static::deleting(fn () => throw new RuntimeException('Multi-tender settlements are append-only.'));
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
