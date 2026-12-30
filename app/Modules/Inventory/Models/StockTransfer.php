<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Branch transfer (plan 4.5): requested -> approved ->
 * in_transit -> received, or cancelled before receipt.
 * Approval writes FEFO allocations and transfer_out movements
 * (stock available at neither branch, valued in transit at
 * source costs); receipt creates one destination batch per
 * allocation preserving per-batch cost/expiry/value.
 *
 * @property int $from_branch_id
 * @property int $to_branch_id
 * @property string $status
 * @property Carbon|null $approved_at
 * @property Carbon|null $received_at
 */
class StockTransfer extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'from_branch_id', 'to_branch_id', 'status',
        'requested_by_membership_id', 'approved_by_membership_id',
        'dispatched_by_membership_id', 'received_by_membership_id',
        'cancelled_by_membership_id',
        'requested_at', 'approved_at', 'dispatched_at', 'received_at', 'cancelled_at',
        'cancel_reason',
        'request_idempotency_key', 'request_payload_hash',
        'approve_idempotency_key', 'approve_payload_hash',
        'dispatch_idempotency_key', 'dispatch_payload_hash',
        'receive_idempotency_key', 'receive_payload_hash',
        'cancel_idempotency_key', 'cancel_payload_hash',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    /** @return HasMany<StockTransferLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockTransferLine::class)->orderBy('ingredient_id');
    }
}
