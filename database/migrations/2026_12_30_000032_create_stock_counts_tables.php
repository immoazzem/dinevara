<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-02d stock counts (plan 4.4): count sessions per
 * branch + ingredient set with an expected-quantity snapshot,
 * post-snapshot movement reconciliation at submission and
 * approval, and count_variance movements on approval — batch
 * quantities are never edited directly.
 *
 * At most one in-flight (open or submitted) count per
 * branch+ingredient: each line carries an `active_key`
 * ("branch:ingredient") while its count is in flight and null
 * afterwards, under a unique index (nulls are distinct in both
 * PostgreSQL and SQLite). Additive only; rollback drops both
 * tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('open'); // open|submitted|approved|rejected
            $table->foreignId('opened_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->foreignId('submitted_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->foreignId('approved_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->foreignId('rejected_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('reject_reason')->nullable();
            // Set when an approval attempt is returned for
            // re-review because the recomputed variance crossed
            // the review trigger after submission (plan 4.4);
            // the hash pins the figures that were returned, so
            // the next approval only proceeds on the same
            // figures or returns again.
            $table->string('rereview_snapshot_hash')->nullable();
            $table->timestamp('returned_for_rereview_at')->nullable();
            // Per-step tenant idempotency (plan 10.5), also
            // claimed in the cross-action registry.
            $table->string('open_idempotency_key')->nullable();
            $table->string('open_payload_hash')->nullable();
            $table->string('submit_idempotency_key')->nullable();
            $table->string('submit_payload_hash')->nullable();
            $table->string('approve_idempotency_key')->nullable();
            $table->string('approve_payload_hash')->nullable();
            $table->string('reject_idempotency_key')->nullable();
            $table->string('reject_payload_hash')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'open_idempotency_key']);
            $table->index(['tenant_id', 'branch_id', 'status']);
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            // Physical remaining (all batches, expired included)
            // at open, plus the movement-ledger watermark the
            // snapshot was taken at: expected later is the
            // snapshot plus physical movements after it.
            $table->bigInteger('expected_milli');
            $table->unsignedBigInteger('snapshot_movement_id')->default(0);
            $table->bigInteger('counted_milli')->nullable();
            $table->unsignedBigInteger('submitted_movement_id')->nullable();
            $table->bigInteger('expected_at_submit_milli')->nullable();
            $table->bigInteger('variance_milli')->nullable();
            // Signed paisa snapshots at weighted-average cost;
            // null when no cost basis exists (never silently
            // zero-valued for the review trigger).
            $table->bigInteger('variance_value_paisa')->nullable();
            $table->bigInteger('counted_value_paisa')->nullable();
            $table->bigInteger('expected_at_approval_milli')->nullable();
            $table->bigInteger('adjustment_milli')->nullable();
            $table->bigInteger('adjustment_value_paisa')->nullable();
            $table->string('active_key')->nullable();
            $table->timestamps();
            $table->unique(['stock_count_id', 'ingredient_id']);
            $table->unique('active_key');
            $table->index(['tenant_id', 'branch_id', 'ingredient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
    }
};
