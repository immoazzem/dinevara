<?php

namespace App\Modules\Floor\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property string $name
 * @property int $branch_id
 * @property int $tenant_id
 * @property string|null $qr_token_hash
 */
class DiningTable extends Model
{
    use BelongsToTenant;

    protected $table = 'tables';

    protected $fillable = ['tenant_id', 'branch_id', 'name', 'zone', 'seats', 'qr_token_hash', 'status_cache', 'pos_x', 'pos_y'];

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<TableSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(TableSession::class, 'table_id');
    }

    public function activeSession(): ?TableSession
    {
        return $this->sessions()
            ->whereIn('status', TableSession::ACTIVE_STATUSES)
            ->latest('id')
            ->first();
    }

    /**
     * Generate (or rotate) the table QR token. The plain token is returned
     * once for printing; only its SHA-256 hash is stored.
     */
    public function generateQrToken(): string
    {
        $plain = Str::random(48);
        $this->forceFill(['qr_token_hash' => hash('sha256', $plain)])->save();

        return $plain;
    }

    public function verifyQrToken(string $plain): bool
    {
        return $this->qr_token_hash !== null
            && hash_equals($this->qr_token_hash, hash('sha256', $plain));
    }

    public function refreshStatusCache(): void
    {
        $this->forceFill(['status_cache' => $this->activeSession() ? 'occupied' : 'free'])->save();
    }
}
