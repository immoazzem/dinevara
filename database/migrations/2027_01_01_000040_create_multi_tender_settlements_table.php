<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-04c corrective (Nila P1): a multi-tender
 * settlement gets its own durable identity row.
 *
 * Derived per-tender keys alone cannot identify a settlement:
 * a subset payload replays as a prefix of the original, and a
 * directly recorded payment/credit entry squatting a derived
 * key can pose as a tender. This append-only row binds the
 * tenant idempotency key to a canonical payload hash and the
 * exact payment/credit rows the settlement created, so replay
 * is all-or-nothing and alias/subset payloads conflict.
 *
 * Rollback refuses while settlement evidence exists: dropping
 * the identity would strand the payments/credit entries it
 * explains and reopen the alias-replay hole.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('multi_tender_settlements')) {
            Schema::create('multi_tender_settlements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained()->restrictOnDelete();
                $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
                // Historical attribution, no FK (financial-evidence pattern).
                $table->unsignedBigInteger('actor_membership_id')->nullable();
                $table->string('idempotency_key');
                $table->char('payload_hash', 64);
                $table->unsignedBigInteger('applied_minor');
                $table->unsignedBigInteger('change_minor');
                $table->unsignedBigInteger('balance_after_minor');
                $table->json('payment_ids');
                $table->json('credit_entry_ids');
                $table->timestamps();
                $table->unique(['tenant_id', 'idempotency_key']);
                $table->index(['tenant_id', 'invoice_id'], 'multi_tender_settlements_invoice_idx');
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_billing_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION '% rows are append-only financial evidence.', TG_TABLE_NAME;
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('DROP TRIGGER IF EXISTS multi_tender_settlements_append_only ON multi_tender_settlements');
            DB::statement('CREATE TRIGGER multi_tender_settlements_append_only BEFORE UPDATE OR DELETE ON multi_tender_settlements FOR EACH ROW EXECUTE FUNCTION guard_billing_append_only()');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('multi_tender_settlements') && DB::table('multi_tender_settlements')->exists()) {
            throw new RuntimeException(
                'Cannot roll back multi-tender settlements while settlement identity evidence exists.',
            );
        }

        if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasTable('multi_tender_settlements')) {
            DB::statement('DROP TRIGGER IF EXISTS multi_tender_settlements_append_only ON multi_tender_settlements');
            // guard_billing_append_only() is shared with migration
            // 000039's tables; only drop it when those are gone too.
            if (! Schema::hasTable('credit_ledger_entries') && ! Schema::hasTable('outstanding_followups')) {
                DB::statement('DROP FUNCTION IF EXISTS guard_billing_append_only()');
            }
        }
        Schema::dropIfExists('multi_tender_settlements');
    }
};
