<?php

namespace App\Modules\Billing\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * Append-only outstanding follow-up events (plan 7):
 * reminder, owner write-off and write-off reversal against
 * one invoice. The follow-up state (open / reminded /
 * settled / written-off) is derived from these events plus
 * the invoice balance, never stored mutably.
 *
 * @property int $invoice_id
 * @property int $branch_id
 * @property string $entry_type
 * @property int $amount_minor
 * @property int|null $reversal_of_id
 * @property int|null $actor_membership_id
 */
class OutstandingFollowup extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'invoice_id', 'entry_type', 'amount_minor',
        'reversal_of_id', 'note', 'actor_membership_id',
        'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    /** Append-only evidence; migration 000039 triggers mirror this for bulk writes. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Outstanding follow-ups are append-only.'));
        static::deleting(fn () => throw new RuntimeException('Outstanding follow-ups are append-only.'));
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<OutstandingFollowup, $this> */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(OutstandingFollowup::class, 'reversal_of_id');
    }

    /** @return HasMany<OutstandingFollowup, $this> */
    public function reversals(): HasMany
    {
        return $this->hasMany(OutstandingFollowup::class, 'reversal_of_id');
    }
}
