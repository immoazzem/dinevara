<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-03b supplier returns and credit application /
 * reversal (plan 5.1-5.2). A return references one goods
 * receipt line: the on-hand part of its batch leaves by a
 * `return` movement, the already-consumed part records a
 * zero-quantity valuation-adjustment cost variance instead of
 * touching consumed allocations, and the whole return grants
 * supplier credit at the batch's cumulative proportional
 * value. Credit application against a future purchase payable
 * and reversal of a grant/application are explicit append-only
 * ledger entries; the balance stays derivable, never stored.
 *
 * supplier_returns is append-only evidence (model guard plus
 * database triggers, like the rest of purchasing). Actor ids
 * are historical attribution with no foreign key, and
 * reversal_of_id likewise: an ON DELETE SET NULL / restrict
 * self-reference would fight the append-only guard and tenant
 * teardown, exactly as in migration 000035. The credit
 * ledger gains the same actor attribution: every grant,
 * application and reversal records who posted it (damaged
 * grants recorded before this migration keep a null actor;
 * their goods receipt carries the attribution). A credit
 * application settles a purchase order payable derived from
 * the order's immutable line snapshots — never a
 * caller-declared reference or amount.
 *
 * Rollback refuses once any return, credit application or
 * reversal evidence exists — dropping it would strand the
 * return movements and credit balance it explains and lose
 * the idempotency duplicate guards. With only damaged-goods
 * grants (000035 evidence) the added columns are empty and
 * roll back cleanly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('goods_receipt_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->bigInteger('quantity_milli');
            // Split decided under lock at recording time:
            // physical leaves the batch, consumed is variance.
            $table->bigInteger('physical_milli');
            $table->bigInteger('consumed_milli');
            $table->bigInteger('credit_amount_paisa');
            $table->bigInteger('physical_value_paisa');
            $table->bigInteger('variance_value_paisa');
            $table->string('reason');
            // recorded|credited (credited once the grant posts;
            // a zero-paisa rounding grant still posts).
            $table->string('status')->default('recorded');
            $table->string('debit_reference')->nullable();
            $table->unsignedBigInteger('recorded_by_membership_id')->nullable(); // historical actor, no FK
            $table->timestamp('returned_at');
            $table->string('idempotency_key');
            $table->string('payload_hash');
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'goods_receipt_line_id']);
            $table->index(['tenant_id', 'supplier_id']);
        });

        Schema::table('supplier_credit_ledger', function (Blueprint $table) {
            // Credit application: the future purchase payable
            // it settles, pinned amount included so cumulative
            // slices cannot exceed it. Reversal: the entry it
            // reverses (historical reference, no FK — see
            // docblock). Reason covers application/reversal.
            $table->string('payable_reference')->nullable();
            $table->bigInteger('payable_amount_paisa')->nullable();
            $table->unsignedBigInteger('reversal_of_id')->nullable();
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('actor_membership_id')->nullable(); // historical actor, no FK
            $table->index(['tenant_id', 'supplier_id', 'payable_reference']);
            $table->index(['tenant_id', 'source_type', 'source_id']);
            $table->index('reversal_of_id');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE TRIGGER supplier_returns_append_only BEFORE UPDATE OR DELETE ON supplier_returns FOR EACH ROW EXECUTE FUNCTION guard_purchasing_append_only()');
        } else {
            DB::statement("CREATE TRIGGER supplier_returns_append_only_update BEFORE UPDATE ON supplier_returns
                BEGIN SELECT RAISE(ABORT, 'supplier_returns is append-only purchasing evidence.'); END");
            DB::statement("CREATE TRIGGER supplier_returns_append_only_delete BEFORE DELETE ON supplier_returns
                BEGIN SELECT RAISE(ABORT, 'supplier_returns is append-only purchasing evidence.'); END");
        }
    }

    public function down(): void
    {
        $evidence = (Schema::hasTable('supplier_returns') && DB::table('supplier_returns')->exists())
            || (Schema::hasTable('supplier_credit_ledger') && Schema::hasColumn('supplier_credit_ledger', 'reversal_of_id')
                && DB::table('supplier_credit_ledger')
                    ->where(fn ($q) => $q->where('entry_type', '!=', 'credit_grant')
                        ->orWhereNotNull('payable_reference')
                        ->orWhereNotNull('reversal_of_id'))
                    ->exists())
            || (Schema::hasTable('purchase_order_lines')
                && DB::table('purchase_order_lines')->where('returned_milli', '>', 0)->exists())
            || (Schema::hasTable('stock_movements')
                && DB::table('stock_movements')->where('type', 'return')->exists());
        if ($evidence) {
            throw new RuntimeException(
                'Cannot roll back supplier returns while return, credit application or reversal evidence exists: '
                .'dropping it would strand the return movements and credit balance it explains.'
            );
        }
        Schema::dropIfExists('supplier_returns');
        if (Schema::hasTable('supplier_credit_ledger') && Schema::hasColumn('supplier_credit_ledger', 'reversal_of_id')) {
            Schema::table('supplier_credit_ledger', function (Blueprint $table) {
                $table->dropIndex(['tenant_id', 'supplier_id', 'payable_reference']);
                $table->dropIndex(['tenant_id', 'source_type', 'source_id']);
                $table->dropIndex(['reversal_of_id']);
                $table->dropColumn(['payable_reference', 'payable_amount_paisa', 'reversal_of_id', 'reason', 'actor_membership_id']);
            });
        }
    }
};
