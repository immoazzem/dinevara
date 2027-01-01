<?php

namespace App\Modules\Billing\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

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
        // Exact bcmath throughout: native int addition or a DB
        // SUM cast would wrap/round to float at signed-64 scale
        // and close the drawer on a fabricated variance.
        $expected = (string) $this->opening_float_minor;
        foreach ($this->payments()->where('method', 'cash')->where('status', 'captured')->get() as $payment) {
            $kept = bcsub(
                (string) ($payment->tendered_minor ?? $payment->amount_minor),
                (string) ($payment->change_minor ?? 0),
            );
            $expected = bcadd($expected, $kept);
        }
        foreach ($this->refunds()->where('status', 'paid')->pluck('amount_minor') as $amount) {
            $expected = bcsub($expected, (string) $amount);
        }
        foreach ($this->movements()->get() as $movement) {
            $expected = $movement->type === 'in'
                ? bcadd($expected, (string) $movement->amount_minor)
                : bcsub($expected, (string) $movement->amount_minor);
        }
        if (bccomp($expected, (string) PHP_INT_MAX) > 0 || bccomp($expected, (string) PHP_INT_MIN) < 0) {
            throw ValidationException::withMessages(['cash' => 'Expected drawer cash exceeds the supported money range.']);
        }

        return (int) $expected;
    }
}
