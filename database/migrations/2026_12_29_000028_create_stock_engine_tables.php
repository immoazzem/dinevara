<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-02a: stock deduction engine (docs/PHASE-3-PLAN.md
 * sections 1, 3, 4.1, 4.2). Batches with preserved value,
 * append-only movement ledger, exactly-once deductions with
 * FEFO allocations and unresolved shortages. Branch strict
 * mode (default off, plan 4.1) and branch timezone (expiry
 * calendar, plan 4.2) live on branches. Additive only.
 * Rollback: drop the stock tables and the two branch columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            // Strict inventory (plan 4.1): when on, a serve whose
            // deduction cannot be fully covered is blocked inside
            // the serve transaction. Default off (permissive).
            $table->boolean('inventory_strict_mode')->default(false);
            // Branch-local calendar for expiry (plan 4.2); null
            // falls back to the tenant timezone, then Asia/Dhaka.
            $table->string('timezone')->nullable();
        });

        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->timestamp('received_at');
            // Calendar expiry (allocatable through end of this
            // date in the branch timezone) and/or explicit expiry
            // instant (allocatable while now < expires_at).
            $table->date('expiry_date')->nullable();
            $table->timestamp('expires_at')->nullable();
            // Milli-units of the ingredient's canonical unit.
            $table->bigInteger('quantity_milli');
            $table->bigInteger('remaining_milli');
            $table->bigInteger('allocated_milli')->default(0);
            // Micro-paisa per canonical unit, derived at receipt;
            // batch_value_paisa is the authoritative preserved
            // value and is never re-derived from this (plan 1.3).
            $table->bigInteger('unit_cost_micro');
            $table->bigInteger('batch_value_paisa');
            $table->bigInteger('allocated_value_paisa')->default(0);
            // opening | manual now; receipt | transfer | count in
            // later slices (P3-02b/c, P3-03).
            $table->string('source_type');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('status')->default('active'); // active|depleted|expired|written_off
            $table->unsignedInteger('version')->default(1);
            // Tenant-scoped receipt idempotency (plan 10.5).
            $table->string('idempotency_key')->nullable();
            $table->string('payload_hash')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'branch_id', 'ingredient_id', 'status']);
        });

        Schema::create('stock_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            // Exactly one deduction per order item (plan 3.2).
            $table->foreignId('order_item_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_version_id')->nullable()->constrained('recipe_versions')->restrictOnDelete();
            $table->string('status'); // pending|posted|shortage|no_recipe
            $table->bigInteger('total_cost_paisa')->default(0);
            $table->string('idempotency_key');
            $table->string('payload_hash');
            $table->foreignId('actor_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'branch_id', 'status']);
        });

        Schema::create('stock_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deduction_id')->constrained('stock_deductions')->cascadeOnDelete();
            $table->foreignId('batch_id')->constrained('stock_batches')->restrictOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->bigInteger('quantity_milli');
            $table->bigInteger('cost_paisa');
            $table->timestamps();
            $table->unique(['deduction_id', 'batch_id']);
            $table->index(['tenant_id', 'batch_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            // Null for shortage movements: a shortage is a
            // management estimate, never a physical batch
            // movement (plan 4.0/4.1).
            $table->foreignId('batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->foreignId('deduction_id')->nullable()->constrained('stock_deductions')->restrictOnDelete();
            // receipt|deduction|shortage now; waste|spoilage|
            // count_variance|transfer_out|transfer_in|return in
            // later slices.
            $table->string('type');
            // Signed milli-units: receipt positive, deduction and
            // shortage (uncovered demand) negative.
            $table->bigInteger('quantity_milli');
            // Signed paisa in the same direction as quantity.
            $table->bigInteger('cost_paisa')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            // Historical attribution only, deliberately NOT a
            // foreign key: SET NULL on membership deletion
            // would UPDATE this append-only ledger and trip its
            // guard trigger, making staff undeletable. The id
            // stays as recorded even after the membership goes.
            $table->unsignedBigInteger('actor_membership_id')->nullable();
            $table->date('business_date');
            $table->string('reason')->nullable();
            // Append-only ledger: created_at only, no updated_at.
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'branch_id', 'ingredient_id', 'type']);
            $table->index(['batch_id']);
        });

        Schema::create('stock_shortages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deduction_id')->constrained('stock_deductions')->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->bigInteger('quantity_milli');
            $table->string('status')->default('unresolved'); // unresolved|resolved
            $table->foreignId('resolved_by_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('resolved_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['deduction_id', 'ingredient_id']);
            $table->index(['tenant_id', 'branch_id', 'status']);
        });

        // Append-only at the database level, including bulk
        // query-builder writes that bypass Eloquent events.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_stock_movement_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'stock_movements is append-only; post a correcting movement instead.';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('CREATE TRIGGER stock_movements_append_only BEFORE UPDATE OR DELETE ON stock_movements FOR EACH ROW EXECUTE FUNCTION guard_stock_movement_append_only()');
        } else {
            DB::statement("CREATE TRIGGER stock_movements_append_only_update BEFORE UPDATE ON stock_movements
                BEGIN SELECT RAISE(ABORT, 'stock_movements is append-only; post a correcting movement instead.'); END");
            DB::statement("CREATE TRIGGER stock_movements_append_only_delete BEFORE DELETE ON stock_movements
                BEGIN SELECT RAISE(ABORT, 'stock_movements is append-only; post a correcting movement instead.'); END");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS stock_movements_append_only ON stock_movements');
            DB::statement('DROP FUNCTION IF EXISTS guard_stock_movement_append_only()');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS stock_movements_append_only_update');
            DB::statement('DROP TRIGGER IF EXISTS stock_movements_append_only_delete');
        }

        Schema::dropIfExists('stock_shortages');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_allocations');
        Schema::dropIfExists('stock_deductions');
        Schema::dropIfExists('stock_batches');

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['inventory_strict_mode', 'timezone']);
        });
    }
};
