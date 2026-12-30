<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PR #48 residuals: unknown-cost provenance must survive
 * consumption (null, never known zero), and a count approval
 * returned for re-review must persist that outcome on its
 * idempotency key so a same-key retry replays it even after
 * the review trigger drops.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_idempotency_keys', function (Blueprint $table) {
            $table->string('outcome')->nullable();
        });
        Schema::table('stock_allocations', function (Blueprint $table) {
            $table->bigInteger('cost_paisa')->nullable()->change();
        });
        Schema::table('stock_deductions', function (Blueprint $table) {
            $table->bigInteger('total_cost_paisa')->nullable()->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('stock_deductions', function (Blueprint $table) {
            $table->bigInteger('total_cost_paisa')->default(0)->change();
        });
        Schema::table('stock_allocations', function (Blueprint $table) {
            $table->bigInteger('cost_paisa')->change();
        });
        Schema::table('stock_idempotency_keys', function (Blueprint $table) {
            $table->dropColumn('outcome');
        });
    }
};
