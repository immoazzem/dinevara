<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-02b corrective: one tenant-scoped idempotency
 * registry across every stock action (plan 10.5). Per-table
 * unique keys alone let one key post a receipt AND a waste
 * movement; the registry makes cross-action reuse a conflict.
 * Existing keys are backfilled from batches, movements,
 * deductions and shortage resolutions. Additive only.
 * Rollback: drop the registry table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key');
            $table->string('action');
            $table->string('payload_hash');
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
        });

        $now = now();
        $sources = [
            // Shortages before movements: a resolution and its
            // correcting movement carry the same key, and the
            // resolution action must win for replay to match.
            ['stock_shortages', 'shortage_resolution', 'resolution_payload_hash'],
            ['stock_batches', 'receipt', 'payload_hash'],
            ['stock_deductions', 'serve_deduction', 'payload_hash'],
            ['stock_movements', 'movement', 'payload_hash'],
        ];
        foreach ($sources as [$tableName, $action, $hashColumn]) {
            $keyColumn = $tableName === 'stock_shortages'
                ? 'resolution_idempotency_key'
                : 'idempotency_key';
            if (! Schema::hasColumn($tableName, $keyColumn)) {
                continue;
            }
            DB::table($tableName)
                ->whereNotNull($keyColumn)
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($action, $hashColumn, $keyColumn, $now) {
                    foreach ($rows as $row) {
                        // First writer wins: a resolution movement
                        // and its shortage carry the same key.
                        DB::table('stock_idempotency_keys')->insertOrIgnore([
                            'tenant_id' => $row->tenant_id,
                            'idempotency_key' => $row->{$keyColumn},
                            'action' => $action,
                            'payload_hash' => (string) ($row->{$hashColumn} ?? ''),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_idempotency_keys');
    }
};
