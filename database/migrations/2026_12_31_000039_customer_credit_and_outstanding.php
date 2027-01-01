<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-04b advanced billing (plan 7): customer credit
 * ledger and outstanding follow-ups.
 *
 * Refundable credits (overpayments and credit notes) are an
 * append-only ledger: the balance is always derived from
 * entries, never stored as a mutable number. Applying credit
 * to an invoice is an allocation-like entry; grant and
 * application are undone only by reversing entries.
 *
 * Outstanding follow-ups are likewise append-only events
 * (reminder / write-off / write-off reversal) against one
 * invoice. A write-off reduces the collectible balance cache
 * without minting a payment; reversing it reopens exactly
 * that part. Actor ids are historical attribution with no
 * foreign key, like refunds and stock movements.
 *
 * Rollback refuses while any credit or follow-up evidence
 * exists: dropping the tables would strand the invoice
 * balances they explain.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('credit_ledger_entries')) {
            Schema::create('credit_ledger_entries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained()->restrictOnDelete();
                $table->foreignId('customer_id')->constrained()->restrictOnDelete();
                // credit_grant | credit_applied | credit_reversed
                $table->string('entry_type');
                $table->bigInteger('amount_minor');
                $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('source_payment_id')->nullable()->constrained('payments')->restrictOnDelete();
                $table->foreignId('reversal_of_id')->nullable()->constrained('credit_ledger_entries')->restrictOnDelete();
                $table->string('reason')->nullable();
                $table->unsignedBigInteger('actor_membership_id')->nullable();
                $table->string('idempotency_key');
                $table->char('payload_hash', 64);
                $table->timestamps();
                $table->unique(['tenant_id', 'idempotency_key']);
                $table->index(['tenant_id', 'customer_id', 'entry_type'], 'credit_ledger_customer_idx');
                $table->index(['tenant_id', 'invoice_id'], 'credit_ledger_invoice_idx');
            });
        }

        if (! Schema::hasTable('outstanding_followups')) {
            Schema::create('outstanding_followups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained()->restrictOnDelete();
                $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
                // reminder | writeoff | writeoff_reversal
                $table->string('entry_type');
                $table->bigInteger('amount_minor')->default(0);
                $table->foreignId('reversal_of_id')->nullable()->constrained('outstanding_followups')->restrictOnDelete();
                $table->string('note')->nullable();
                $table->unsignedBigInteger('actor_membership_id')->nullable();
                $table->string('idempotency_key');
                $table->char('payload_hash', 64);
                $table->timestamps();
                $table->unique(['tenant_id', 'idempotency_key']);
                $table->index(['tenant_id', 'invoice_id', 'entry_type'], 'outstanding_followups_invoice_idx');
                $table->index(['tenant_id', 'branch_id', 'entry_type'], 'outstanding_followups_branch_idx');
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
            // Guarded so a repeated/partial up is safe.
            DB::statement('DROP TRIGGER IF EXISTS credit_ledger_entries_append_only ON credit_ledger_entries');
            DB::statement('CREATE TRIGGER credit_ledger_entries_append_only BEFORE UPDATE OR DELETE ON credit_ledger_entries FOR EACH ROW EXECUTE FUNCTION guard_billing_append_only()');
            DB::statement('DROP TRIGGER IF EXISTS outstanding_followups_append_only ON outstanding_followups');
            DB::statement('CREATE TRIGGER outstanding_followups_append_only BEFORE UPDATE OR DELETE ON outstanding_followups FOR EACH ROW EXECUTE FUNCTION guard_billing_append_only()');
        }
    }

    public function down(): void
    {
        $evidence = (Schema::hasTable('credit_ledger_entries') && DB::table('credit_ledger_entries')->exists())
            || (Schema::hasTable('outstanding_followups') && DB::table('outstanding_followups')->exists());
        if ($evidence) {
            throw new RuntimeException(
                'Cannot roll back customer credit and outstanding follow-ups while ledger or follow-up evidence exists.',
            );
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            // DROP TRIGGER ... ON a missing table errors even
            // with IF EXISTS, so guard each table for a
            // repeated/legacy down.
            if (Schema::hasTable('credit_ledger_entries')) {
                DB::statement('DROP TRIGGER IF EXISTS credit_ledger_entries_append_only ON credit_ledger_entries');
            }
            if (Schema::hasTable('outstanding_followups')) {
                DB::statement('DROP TRIGGER IF EXISTS outstanding_followups_append_only ON outstanding_followups');
            }
            // Migration 000040's settlement trigger shares this
            // function; dropping it while that table exists fails
            // on the dependent trigger.
            if (! Schema::hasTable('multi_tender_settlements')) {
                DB::statement('DROP FUNCTION IF EXISTS guard_billing_append_only()');
            }
        }
        Schema::dropIfExists('outstanding_followups');
        Schema::dropIfExists('credit_ledger_entries');
    }
};
