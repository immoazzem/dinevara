<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-04a advanced billing (plan 7): refund request /
 * approval depth on the preserved v1 refund rows. The v1
 * `refunds` row already is the request (requested ->
 * approved -> paid); this adds who requested it, when it was
 * approved, terminal rejection evidence, and the idempotency
 * payload hash so a reused key with a different payload is a
 * conflict instead of a silent replay (plan 10.5).
 *
 * Actor ids are historical attribution with no foreign key,
 * like stock_movements: ON DELETE SET NULL would UPDATE
 * financial evidence and make staff undeletable. The existing
 * approved_by_membership_id FK is left as v1 shipped it.
 *
 * Rollback refuses while any refund carries the new evidence
 * (requester, approval time, rejection, payload hash, or a
 * rejected status): dropping the columns would destroy the
 * attribution and rejection record. Legacy-only refunds roll
 * back and re-apply cleanly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->unsignedBigInteger('requested_by_membership_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by_membership_id')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->char('idempotency_payload_hash', 64)->nullable();
            $table->index(['tenant_id', 'payment_id', 'status'], 'refunds_tenant_payment_status_idx');
            $table->index(['tenant_id', 'invoice_id', 'status'], 'refunds_tenant_invoice_status_idx');
        });
    }

    public function down(): void
    {
        $evidence = DB::table('refunds')
            ->where(function ($query) {
                $query->whereNotNull('requested_by_membership_id')
                    ->orWhereNotNull('approved_at')
                    ->orWhereNotNull('rejected_by_membership_id')
                    ->orWhereNotNull('rejected_at')
                    ->orWhereNotNull('rejection_reason')
                    ->orWhereNotNull('idempotency_payload_hash')
                    ->orWhere('status', 'rejected');
            })
            ->exists();
        if ($evidence) {
            throw new RuntimeException(
                'Cannot roll back refund approval depth while refunds carry request/approval/rejection evidence.',
            );
        }

        Schema::table('refunds', function (Blueprint $table) {
            $table->dropIndex('refunds_tenant_payment_status_idx');
            $table->dropIndex('refunds_tenant_invoice_status_idx');
            $table->dropColumn([
                'requested_by_membership_id',
                'approved_at',
                'rejected_by_membership_id',
                'rejected_at',
                'rejection_reason',
                'idempotency_payload_hash',
            ]);
        });
    }
};
