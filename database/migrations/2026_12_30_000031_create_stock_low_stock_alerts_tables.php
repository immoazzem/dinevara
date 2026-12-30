<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-02c low-stock alerts (plan 4.3): one reorder
 * point per branch+ingredient and stateful alerts — at most
 * one open alert per branch+ingredient (partial unique index,
 * both PostgreSQL and SQLite), opened when available stock
 * crosses below the point and closed when it rises above it.
 * Additive only. Rollback drops both tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_ingredient_reorder_points', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('reorder_point_milli');
            $table->timestamps();
            $table->unique(['branch_id', 'ingredient_id']);
        });

        Schema::create('stock_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('open'); // open|closed
            $table->bigInteger('reorder_point_milli');
            $table->bigInteger('opened_available_milli');
            $table->timestamp('opened_at');
            $table->bigInteger('closed_available_milli')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'ingredient_id', 'status']);
        });

        DB::statement("CREATE UNIQUE INDEX stock_alerts_one_open ON stock_alerts (branch_id, ingredient_id) WHERE status = 'open'");
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_alerts');
        Schema::dropIfExists('branch_ingredient_reorder_points');
    }
};
