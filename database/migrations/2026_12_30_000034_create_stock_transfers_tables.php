<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-02e branch transfers (plan 4.5): a transfer is
 * requested, approved (FEFO allocations per source batch are
 * written and stock leaves the source branch as transfer_out
 * movements — available at neither branch, valued in transit
 * at source batch costs), dispatched, then received as one
 * destination batch per allocation preserving that batch's
 * individual cost, expiry and allocated paisa value exactly.
 * Cancelling before receipt reverses the allocations back
 * onto the source batches, restoring each batch's cumulative
 * valuation position.
 *
 * Rollback refuses while any transfer is approved or
 * in_transit: that stock is already deducted at the source
 * and exists only as transfer allocations, so dropping the
 * tables would strand it with no destination and no way
 * back. Receive or cancel those transfers first.
 *
 * Double-deduction prevention: allocations are unique per
 * (transfer_line, source_batch) and destination batches carry
 * a unique transfer_allocation_id, so a retried receipt finds
 * the existing destination batches instead of creating more.
 * allocated_value_paisa / unit_cost_micro are nullable:
 * unknown-cost provenance stays unknown (null), never zero.
 * Additive only; rollback drops the transfer tables and the
 * two batch link columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('to_branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('status')->default('requested'); // requested|approved|in_transit|received|cancelled
            $table->foreignId('requested_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->foreignId('approved_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->foreignId('dispatched_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->foreignId('received_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->foreignId('cancelled_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            // Per-step tenant idempotency (plan 10.5), also
            // claimed in the cross-action registry.
            $table->string('request_idempotency_key')->nullable();
            $table->string('request_payload_hash')->nullable();
            $table->string('approve_idempotency_key')->nullable();
            $table->string('approve_payload_hash')->nullable();
            $table->string('dispatch_idempotency_key')->nullable();
            $table->string('dispatch_payload_hash')->nullable();
            $table->string('receive_idempotency_key')->nullable();
            $table->string('receive_payload_hash')->nullable();
            $table->string('cancel_idempotency_key')->nullable();
            $table->string('cancel_payload_hash')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'request_idempotency_key']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'from_branch_id', 'status']);
            $table->index(['tenant_id', 'to_branch_id', 'status']);
        });

        Schema::create('stock_transfer_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->bigInteger('quantity_milli');
            $table->timestamps();
            $table->unique(['stock_transfer_id', 'ingredient_id']);
        });

        Schema::create('stock_transfer_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_transfer_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_batch_id')->constrained('stock_batches')->restrictOnDelete();
            $table->bigInteger('quantity_milli');
            // Preserved per-batch cost (plan 4.5): never blended.
            // Null when the source batch cost is unknown.
            $table->bigInteger('unit_cost_micro')->nullable();
            $table->bigInteger('allocated_value_paisa')->nullable();
            $table->date('expiry_date')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('destination_batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['stock_transfer_line_id', 'source_batch_id']);
            $table->index(['tenant_id', 'source_batch_id']);
        });

        Schema::table('stock_batches', function (Blueprint $table) {
            // Identity link to the source batch a transfer
            // destination batch came from (plan 4.5).
            $table->foreignId('source_batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            // Unique per transfer allocation: a retried receipt
            // finds the existing destination batch. Plain column
            // (no FK) to avoid a circular FK with
            // stock_transfer_allocations.destination_batch_id on
            // SQLite; uniqueness is the guard that matters.
            $table->unsignedBigInteger('transfer_allocation_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        // Destructive-rollback guard, before anything drops:
        // approved/in-transit stock has left the source batch
        // (transfer_out posted, remaining reduced) and is
        // held only by these tables. Dropping them would
        // strand that quantity and value permanently — no
        // destination batch, no allocation to reverse.
        // Requested (nothing moved), cancelled (reversed
        // back) and received (destination batches stand)
        // transfers roll back safely.
        if (Schema::hasTable('stock_transfers')
            && DB::table('stock_transfers')->whereIn('status', ['approved', 'in_transit'])->exists()) {
            throw new RuntimeException(
                'Cannot roll back stock transfers while a transfer is approved or in transit: '
                .'receive or cancel it first, otherwise its in-transit stock would be stranded.'
            );
        }
        // Transfer tables first: on a populated database the
        // allocations' batch FKs (and destination batches'
        // source_batch_id self-reference) otherwise block the
        // stock_batches rebuild SQLite needs to drop the link
        // columns — FK constraint failed on drop table.
        Schema::dropIfExists('stock_transfer_allocations');
        Schema::dropIfExists('stock_transfer_lines');
        Schema::dropIfExists('stock_transfers');
        if (DB::connection()->getDriverName() === 'sqlite') {
            // Dropping the FK link column rebuilds
            // stock_batches; populated movement/batch rows
            // referencing it would fail the rebuild's drop
            // table. Defer FK enforcement to commit: by then
            // the rebuilt table stands under the same name
            // with the same ids, so every reference resolves.
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
        Schema::table('stock_batches', function (Blueprint $table) {
            $table->dropUnique(['transfer_allocation_id']);
            $table->dropConstrainedForeignId('source_batch_id');
            $table->dropColumn('transfer_allocation_id');
        });
    }
};
