<?php

namespace App\Modules\Ordering;

use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Platform\Models\Tenant;

/**
 * Guest authorization binding for QR ordering (Phase 2B corrective
 * pass). A guest is authorized for exactly one dining session on one
 * table under one QR token generation:
 *
 * - the browser session stores {table_id, token_hash, session_id};
 * - every Livewire action and tracking request revalidates the
 *   binding against the database (token rotation changes the hash
 *   and revokes the binding immediately);
 * - transfer (session moves to another table), merge (source session
 *   closes merged_out) and closure revoke action authorization;
 * - a closed session keeps a read-only summary of its own orders
 *   only — a later session on the same table is never visible
 *   without a fresh QR scan.
 */
class QrGuestBinding
{
    public static function key(int $tenantId): string
    {
        return 'qr_guest:'.$tenantId;
    }

    /** @return array{table_id: int, token_hash: string, session_id: ?int, scan_max_session_id?: int}|null */
    public static function get(int $tenantId): ?array
    {
        $binding = session(self::key($tenantId));

        return is_array($binding) && isset($binding['table_id'], $binding['token_hash']) ? $binding : null;
    }

    public static function bind(Tenant $tenant, DiningTable $table): void
    {
        $existing = self::get($tenant->id);
        $sessionId = null;

        // A rescan of the same table under the same token generation
        // keeps the bound dining session while it is still live.
        if ($existing
            && (int) $existing['table_id'] === $table->id
            && hash_equals((string) $existing['token_hash'], (string) $table->qr_token_hash)
            && ! empty($existing['session_id'])) {
            $session = TableSession::withoutTenantScope()->find((int) $existing['session_id']);
            if ($session && $session->table_id === $table->id && $session->isActive()) {
                $sessionId = $session->id;
            }
        }

        // Bind to the table's active dining session as soon as one
        // is available — including before the guest's first order —
        // so tracking and realtime authorization work immediately.
        if ($sessionId === null) {
            $sessionId = $table->activeSession()?->id;
        }

        session([self::key($tenant->id) => [
            'table_id' => $table->id,
            'token_hash' => (string) $table->qr_token_hash,
            'session_id' => $sessionId,
            // Highest session id that existed at scan time. Sessions
            // created later have higher ids; if one of those has
            // already ended, this browser must rescan instead of
            // silently inheriting a subsequent session.
            'scan_max_session_id' => (int) TableSession::withoutTenantScope()
                ->where('table_id', $table->id)->max('id'),
        ]]);
    }

    public static function bindSession(int $tenantId, int $sessionId): void
    {
        $binding = self::get($tenantId);
        if ($binding === null) {
            return;
        }
        $binding['session_id'] = $sessionId;
        session([self::key($tenantId) => $binding]);
    }

    public static function revoke(int $tenantId): void
    {
        session()->forget(self::key($tenantId));
    }

    /**
     * Validate the binding for a table. Returns the bound dining
     * session when one is bound and still belongs to this table.
     *
     * @param  bool  $forAction  true: session must be active (open /
     *                           bill_requested / settling); false:
     *                           read-only tracking of the guest's own
     *                           closed session is allowed, merged or
     *                           transferred sessions are revoked.
     */
    public static function validate(Tenant $tenant, DiningTable $table, bool $forAction): ?TableSession
    {
        $binding = self::get($tenant->id);

        if ($binding === null
            || (int) $binding['table_id'] !== $table->id
            || ! hash_equals((string) $binding['token_hash'], (string) $table->qr_token_hash)) {
            self::revoke($tenant->id);
            abort(403, 'Invalid table link. Please scan the QR code on your table.');
        }

        if (empty($binding['session_id'])) {
            // No session was active at scan time. Bind to the first
            // session opened after the scan as soon as it is
            // available — but never silently inherit a subsequent
            // session: if a post-scan session has already ended, the
            // guest must rescan the table QR.
            $scanMax = (int) ($binding['scan_max_session_id'] ?? 0);
            $endedSinceScan = TableSession::withoutTenantScope()
                ->where('tenant_id', $tenant->id)
                ->where('table_id', $table->id)
                ->where('id', '>', $scanMax)
                ->where('status', 'closed')
                ->exists();
            if ($endedSinceScan) {
                self::revoke($tenant->id);
                abort(403, 'Your table session has ended. Please scan the QR code on your table.');
            }

            $active = $table->activeSession();
            if ($active !== null && $active->id > $scanMax) {
                self::bindSession($tenant->id, $active->id);

                return $active;
            }

            return null;
        }

        $session = TableSession::withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->find((int) $binding['session_id']);

        if ($session === null || $session->table_id !== $table->id || $session->wasMergedOut()) {
            self::revoke($tenant->id);
            abort(403, 'Your table session has ended. Please scan the QR code on your table.');
        }

        if ($forAction && ! $session->isActive()) {
            abort(403, 'Your table session has ended. Please scan the QR code on your table.');
        }

        return $session;
    }

    /**
     * Channel authorization for qr-session.{id}: the guest must be
     * bound to exactly this session under the table's current token
     * generation, and the session must still be active.
     */
    public static function authorizesSession(int $tenantId, int $sessionId): bool
    {
        $binding = self::get($tenantId);
        if ($binding === null || (int) ($binding['session_id'] ?? 0) !== $sessionId) {
            return false;
        }

        $session = TableSession::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->with('table')
            ->find($sessionId);

        return $session !== null
            && $session->isActive()
            && ! $session->wasMergedOut()
            && $session->table_id === (int) $binding['table_id']
            && $session->table !== null
            && hash_equals((string) $binding['token_hash'], (string) $session->table->qr_token_hash);
    }
}
