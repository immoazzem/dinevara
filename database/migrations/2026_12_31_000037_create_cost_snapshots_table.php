<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 food-cost milestone (plan 6.1): historical
 * reference-cost snapshots at period close. A closed
 * period reads its snapshot, so later purchases or price
 * corrections never rewrite the reported theoretical cost.
 * Snapshots are append-only evidence: model and database
 * triggers refuse updates/deletes, and rollback refuses
 * while any snapshot exists. The period-close marker is
 * captured in the same transaction as the snapshot set:
 * it is what makes a period closed (an empty ingredient
 * set closes with no snapshots), and snapshot rows without
 * a marker are a partial capture, never a close.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cost_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            // Micro-paisa per canonical unit; null when no
            // reference cost existed at close (incomplete,
            // never silently zero).
            $table->bigInteger('reference_cost_micro')->nullable();
            $table->bigInteger('closing_quantity_milli');
            // Null when closing value contains unknown-cost
            // stock.
            $table->bigInteger('closing_value_paisa')->nullable();
            // Historical attribution, deliberately no FK:
            // SET NULL on membership deletion would UPDATE
            // this append-only evidence.
            $table->unsignedBigInteger('closed_by_membership_id')->nullable();
            $table->timestamp('computed_at');
            $table->timestamps();
            $table->unique(
                ['tenant_id', 'branch_id', 'ingredient_id', 'period_start', 'period_end'],
                'cost_snapshots_period_unique',
            );
            $table->index(['tenant_id', 'branch_id', 'period_start', 'period_end']);
        });

        Schema::create('food_cost_period_closes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            // Historical attribution, deliberately no FK,
            // exactly like cost_snapshots.
            $table->unsignedBigInteger('closed_by_membership_id')->nullable();
            $table->timestamp('computed_at');
            $table->timestamps();
            $table->unique(
                ['tenant_id', 'branch_id', 'period_start', 'period_end'],
                'food_cost_period_closes_period_unique',
            );
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_cost_snapshot_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'cost_snapshots is append-only; a closed period cannot be rewritten.';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('CREATE TRIGGER cost_snapshots_append_only BEFORE UPDATE OR DELETE ON cost_snapshots FOR EACH ROW EXECUTE FUNCTION guard_cost_snapshot_append_only()');
            DB::statement('CREATE TRIGGER food_cost_period_closes_append_only BEFORE UPDATE OR DELETE ON food_cost_period_closes FOR EACH ROW EXECUTE FUNCTION guard_cost_snapshot_append_only()');
        } else {
            DB::statement("CREATE TRIGGER cost_snapshots_append_only_update BEFORE UPDATE ON cost_snapshots
                BEGIN SELECT RAISE(ABORT, 'cost_snapshots is append-only; a closed period cannot be rewritten.'); END");
            DB::statement("CREATE TRIGGER cost_snapshots_append_only_delete BEFORE DELETE ON cost_snapshots
                BEGIN SELECT RAISE(ABORT, 'cost_snapshots is append-only; a closed period cannot be rewritten.'); END");
            DB::statement("CREATE TRIGGER food_cost_period_closes_append_only_update BEFORE UPDATE ON food_cost_period_closes
                BEGIN SELECT RAISE(ABORT, 'food_cost_period_closes is append-only; a closed period cannot be rewritten.'); END");
            DB::statement("CREATE TRIGGER food_cost_period_closes_append_only_delete BEFORE DELETE ON food_cost_period_closes
                BEGIN SELECT RAISE(ABORT, 'food_cost_period_closes is append-only; a closed period cannot be rewritten.'); END");
        }
    }

    public function down(): void
    {
        if ((Schema::hasTable('cost_snapshots') && DB::table('cost_snapshots')->exists())
            || (Schema::hasTable('food_cost_period_closes') && DB::table('food_cost_period_closes')->exists())) {
            throw new RuntimeException(
                'Cannot roll back cost snapshots while closed-period evidence exists: '
                .'dropping it would let a historical food-cost report change its reference costs.'
            );
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS cost_snapshots_append_only ON cost_snapshots');
            DB::statement('DROP TRIGGER IF EXISTS food_cost_period_closes_append_only ON food_cost_period_closes');
            Schema::dropIfExists('food_cost_period_closes');
            Schema::dropIfExists('cost_snapshots');
            DB::statement('DROP FUNCTION IF EXISTS guard_cost_snapshot_append_only()');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS cost_snapshots_append_only_update');
            DB::statement('DROP TRIGGER IF EXISTS cost_snapshots_append_only_delete');
            DB::statement('DROP TRIGGER IF EXISTS food_cost_period_closes_append_only_update');
            DB::statement('DROP TRIGGER IF EXISTS food_cost_period_closes_append_only_delete');
            Schema::dropIfExists('food_cost_period_closes');
            Schema::dropIfExists('cost_snapshots');
        }
    }
};
