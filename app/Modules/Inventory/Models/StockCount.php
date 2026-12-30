<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Stock count session for one branch + ingredient set (plan
 * 4.4): open -> submitted -> approved/rejected. Approval posts
 * count_variance movements; batch quantities are never edited
 * directly, so the movement ledger always reconciles.
 *
 * @property int $branch_id
 * @property string $status
 * @property int|null $opened_by_membership_id
 * @property int|null $submitted_by_membership_id
 * @property int|null $approved_by_membership_id
 * @property Carbon|null $opened_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $approved_at
 */
class StockCount extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'status',
        'opened_by_membership_id', 'submitted_by_membership_id',
        'approved_by_membership_id', 'rejected_by_membership_id',
        'opened_at', 'submitted_at', 'approved_at', 'rejected_at',
        'reject_reason', 'rereview_snapshot_hash', 'returned_for_rereview_at',
        'open_idempotency_key', 'open_payload_hash',
        'submit_idempotency_key', 'submit_payload_hash',
        'approve_idempotency_key', 'approve_payload_hash',
        'reject_idempotency_key', 'reject_payload_hash',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'returned_for_rereview_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<StockCountLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class)->orderBy('ingredient_id');
    }
}
