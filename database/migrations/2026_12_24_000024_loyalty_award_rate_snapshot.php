<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QA round 6 loyalty net-spend reconciliation: the earn row
 * snapshots the award rate (points per ৳100) it was granted
 * under, so a later refund can recompute the net-spend target
 * with the original rate even if the owner changed the
 * configured rate in between. Nullable: legacy earn rows
 * predate the snapshot and fall back to the current rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->unsignedInteger('award_rate_snapshot')->nullable()->after('points_delta');
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->dropColumn('award_rate_snapshot');
        });
    }
};
