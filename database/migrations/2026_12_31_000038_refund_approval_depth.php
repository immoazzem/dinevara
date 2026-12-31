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
 * approved, terminal rejection evidence, who paid it, and the
 * idempotency payload hash so a reused key with a different
 * payload is a conflict instead of a silent replay (plan 10.5).
 *
 * Actor ids are historical attribution with no foreign key,
 * like stock_movements: ON DELETE SET NULL would UPDATE
 * financial evidence and make staff undeletable. That includes
 * the v1 approved_by_membership_id column (migration 000011):
 * its nullOnDelete FK is dropped here so deleting an approver
 * can never rewrite who approved a refund (Nila P1).
 *
 * Rollback refuses while any refund carries the new evidence
 * (requester, approval time, rejection, payer, payload hash,
 * or a rejected status), or while an approver id no longer
 * resolves to a membership: restoring the v1 FK would then
 * fail or destroy the attribution. Legacy-only refunds whose
 * approver still exists roll back and re-apply cleanly, with
 * the FK restored on rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropForeign(['approved_by_membership_id']);
        });
        Schema::table('refunds', function (Blueprint $table) {
            $table->unsignedBigInteger('requested_by_membership_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by_membership_id')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->unsignedBigInteger('paid_by_membership_id')->nullable();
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
                    ->orWhereNotNull('paid_by_membership_id')
                    ->orWhereNotNull('idempotency_payload_hash')
                    ->orWhere('status', 'rejected');
            })
            ->exists();
        $orphanedApprover = DB::table('refunds')
            ->leftJoin('tenant_memberships', 'tenant_memberships.id', '=', 'refunds.approved_by_membership_id')
            ->whereNotNull('refunds.approved_by_membership_id')
            ->whereNull('tenant_memberships.id')
            ->exists();
        if ($evidence || $orphanedApprover) {
            throw new RuntimeException(
                'Cannot roll back refund approval depth while refunds carry request/approval/rejection/payment evidence or an approver who no longer exists.',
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
                'paid_by_membership_id',
                'idempotency_payload_hash',
            ]);
        });
        Schema::table('refunds', function (Blueprint $table) {
            $table->foreign('approved_by_membership_id')
                ->references('id')->on('tenant_memberships')->nullOnDelete();
        });
    }
};
