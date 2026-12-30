<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-02b: waste/spoilage movements, expiry write-off
 * and shortage resolution (plan 4.1-4.3). Movements gain
 * tenant-scoped idempotency (key on the first movement of a
 * group, group id on every movement) and shortages record how
 * they were resolved. Additive only.
 * Rollback: drop the added columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->string('movement_group_id')->nullable()->index();
            $table->string('idempotency_key')->nullable();
            $table->string('payload_hash')->nullable();
            $table->unique(['tenant_id', 'idempotency_key']);
        });

        Schema::table('stock_shortages', function (Blueprint $table) {
            // accept (variance accepted, no stock touched) or
            // allocate (correcting movements from later stock).
            $table->string('resolution_mode')->nullable();
            $table->string('resolution_reason')->nullable();
            $table->string('resolution_idempotency_key')->nullable();
            $table->string('resolution_payload_hash')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_shortages', function (Blueprint $table) {
            $table->dropColumn([
                'resolution_mode', 'resolution_reason',
                'resolution_idempotency_key', 'resolution_payload_hash',
            ]);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            // Indexes first: SQLite refuses to drop a column an
            // index still references.
            $table->dropUnique(['tenant_id', 'idempotency_key']);
            $table->dropIndex(['movement_group_id']);
            $table->dropColumn(['movement_group_id', 'idempotency_key', 'payload_hash']);
        });
    }
};
