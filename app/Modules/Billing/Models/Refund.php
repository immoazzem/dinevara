<?php

namespace App\Modules\Billing\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A refund request and its approval/payment lifecycle
 * (requested -> approved -> paid, or requested -> rejected).
 * Requester/approver/rejecter/payer ids are historical
 * attribution with no
 * foreign key (migration 000038), so deleting a membership
 * never rewrites financial evidence.
 *
 * @property string $status
 * @property int $amount_minor
 * @property int|null $requested_by_membership_id
 * @property int|null $approved_by_membership_id
 * @property int|null $rejected_by_membership_id
 * @property int|null $paid_by_membership_id
 */
class Refund extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'payment_id', 'invoice_id', 'amount_minor', 'reason_code',
        'requested_by_membership_id', 'approved_by_membership_id', 'approved_at',
        'rejected_by_membership_id', 'rejected_at', 'rejection_reason',
        'status', 'paid_by_membership_id', 'cash_register_session_id', 'idempotency_key', 'idempotency_payload_hash',
        'original_payment_amount_snapshot', 'original_invoice_total_snapshot', 'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
