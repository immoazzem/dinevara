<?php

namespace App\Modules\Billing\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $status
 * @property int $opening_float_minor
 * @property int|null $expected_cash_minor
 * @property int|null $counted_cash_minor
 * @property int|null $variance_minor
 */
class CashRegisterSession extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'cash_register_id', 'business_date', 'opened_by',
        'opened_at', 'opening_float_minor', 'closed_by', 'closed_at',
        'expected_cash_minor', 'counted_cash_minor', 'counted_by', 'counted_at',
        'variance_minor', 'status',
    ];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'opened_at' => 'datetime', 'closed_at' => 'datetime', 'counted_at' => 'datetime'];
    }

    /** @return BelongsTo<CashRegister, $this> */
    public function register(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class, 'cash_register_id');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** @return HasMany<CashMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    /**
     * Expected cash per spec 8.5 (no double-counting): opening float
     * + captured cash payments (tendered - change, by payment ID)
     * - paid cash refunds (by refund ID)
     * + cash-in movements - cash-out movements.
     * Allocations settle invoices; they are never counted as cash.
     */
    public function expectedCashMinor(): int
    {
        $cashIn = (int) $this->payments()
            ->where('method', 'cash')
            ->where('status', 'captured')
            ->get()
            ->sum(fn (Payment $p) => $p->cashKeptMinor());

        $refundsOut = (int) $this->refunds()
            ->where('status', 'paid')
            ->sum('amount_minor');

        $movementsIn = (int) $this->movements()->where('type', 'in')->sum('amount_minor');
        $movementsOut = (int) $this->movements()->whereIn('type', ['out', 'drop', 'payout'])->sum('amount_minor');

        return $this->opening_float_minor + $cashIn - $refundsOut + $movementsIn - $movementsOut;
    }
}
