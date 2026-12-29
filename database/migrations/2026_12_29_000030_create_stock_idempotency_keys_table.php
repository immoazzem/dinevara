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
 * deductions and shortage resolutions. Movement keys are
 * classified by the action that wrote them (an expiry
 * write-off spoilage movement is `expiry_writeoff`, a
 * shortage_resolution movement is `shortage_resolution`), so
 * their replays still match. Legacy external keys carrying
 * the reserved `serve:` prefix are NOT backfilled — only
 * deductions may own that prefix; a legacy batch/movement/
 * resolution key with it can never replay and must not block
 * a future internal serve deduction. Additive only.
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
                ->chunkById(500, function ($rows) use ($tableName, $action, $hashColumn, $keyColumn, $now) {
                    foreach ($rows as $row) {
                        $key = (string) $row->{$keyColumn};
                        if ($tableName !== 'stock_deductions' && str_starts_with($key, 'serve:')) {
                            // Reserved for internal serve
                            // deductions; see docblock.
                            continue;
                        }
                        $rowAction = $action;
                        if ($tableName === 'stock_movements') {
                            // Classify by the writing action, not
                            // the table: replay claims must match.
                            $rowAction = match (true) {
                                ($row->type ?? null) === 'shortage_resolution' => 'shortage_resolution',
                                ($row->type ?? null) === 'spoilage'
                                    && strtolower(trim((string) ($row->reason ?? ''))) === 'expiry'
                                    && ($row->reference_type ?? null) === 'stock_batch' => 'expiry_writeoff',
                                default => 'movement',
                            };
                        }
                        // First writer wins: a resolution movement
                        // and its shortage carry the same key.
                        DB::table('stock_idempotency_keys')->insertOrIgnore([
                            'tenant_id' => $row->tenant_id,
                            'idempotency_key' => $key,
                            'action' => $rowAction,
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
