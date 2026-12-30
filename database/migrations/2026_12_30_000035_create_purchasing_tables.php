<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-03a suppliers & purchases (plan 5): suppliers,
 * purchase orders with immutable unit-price snapshots, partial
 * goods receipts (accepted creates a stock batch at cumulative
 * proportional value against the line snapshot; damaged never
 * enters stock and grants supplier credit valued from the same
 * snapshot — no batch exists for it), an append-only supplier
 * credit ledger (balance always derivable, never a mutable
 * field) and append-only purchase price history.
 *
 * Duplicate prevention: tenant idempotency keys per action
 * (also claimed in the cross-action registry), and
 * (supplier_id, supplier_invoice_no) unique on purchase
 * orders when an invoice number is given. Receipts carry the
 * invoice number of their PO; partial receipts against one
 * invoice share it, a different PO claiming it conflicts.
 *
 * Snapshots and evidence are immutable at the database
 * level too (triggers below), including bulk writes that
 * bypass the Eloquent model guards: PO line snapshots never
 * change and lines only join a draft order, PO identity /
 * invoice / order-cancel evidence is write-once, and goods
 * receipts, receipt lines, the credit ledger and price
 * history are append-only. The line trigger locks the
 * parent PO row before reading its status, so a bulk line
 * insert/delete serializes against ordering (which locks
 * the PO row) instead of passing on a stale draft snapshot
 * and committing into an ordered order. Actor ids on this
 * immutable evidence are historical attribution with no
 * foreign key, like stock_movements: ON DELETE SET NULL
 * would UPDATE the evidence and trip its guard trigger,
 * making staff undeletable.
 *
 * Rollback refuses once purchasing evidence exists — any
 * goods receipt, credit-ledger or price-history row, any
 * purchase batch, or any PO that was ever ordered (including
 * cancelled after ordering). Dropping the tables then would
 * destroy the duplicate-prevention evidence (supplier
 * invoice uniqueness, idempotency keys, credit balance)
 * while received batches/movements survive pointing at
 * receipt ids a re-apply would reuse for unrelated rows, so
 * the same delivery could be received twice. Draft /
 * never-ordered cancelled paperwork and suppliers alone
 * roll back and re-apply cleanly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('contact')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('idempotency_key')->nullable();
            $table->string('payload_hash')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            // draft|ordered|partially_received|received|cancelled
            $table->string('status')->default('draft');
            $table->string('supplier_invoice_no')->nullable();
            $table->unsignedBigInteger('created_by_membership_id')->nullable(); // historical actor, no FK (see docblock)
            $table->unsignedBigInteger('ordered_by_membership_id')->nullable(); // historical actor, no FK (see docblock)
            $table->unsignedBigInteger('cancelled_by_membership_id')->nullable(); // historical actor, no FK (see docblock)
            $table->timestamp('ordered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->string('create_idempotency_key')->nullable();
            $table->string('create_payload_hash')->nullable();
            $table->string('order_idempotency_key')->nullable();
            $table->string('order_payload_hash')->nullable();
            $table->string('cancel_idempotency_key')->nullable();
            $table->string('cancel_payload_hash')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'create_idempotency_key']);
            // One PO per supplier invoice (plan 5.2); nulls
            // never collide on either engine.
            $table->unique(['supplier_id', 'supplier_invoice_no']);
            $table->index(['tenant_id', 'branch_id', 'status']);
            $table->index(['tenant_id', 'supplier_id', 'status']);
        });

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->bigInteger('ordered_milli');
            // Immutable snapshot: micro-paisa per canonical
            // unit, and the exact line value derived from it
            // at order creation (plan 1.3 valuation boundary).
            $table->bigInteger('unit_price_micro');
            $table->bigInteger('line_value_paisa');
            // Cumulative accepted (stock received) and damaged.
            $table->bigInteger('received_milli')->default(0);
            $table->bigInteger('damaged_milli')->default(0);
            $table->bigInteger('returned_milli')->default(0);
            $table->timestamps();
            $table->unique(['purchase_order_id', 'ingredient_id']);
        });

        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('received_by_membership_id')->nullable(); // historical actor, no FK (see docblock)
            $table->timestamp('received_at');
            $table->string('supplier_invoice_no')->nullable();
            $table->string('idempotency_key');
            $table->string('payload_hash');
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'purchase_order_id']);
        });

        Schema::create('goods_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('goods_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_line_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('received_milli'); // accepted + damaged
            $table->bigInteger('accepted_milli');
            $table->bigInteger('damaged_milli')->default(0);
            $table->bigInteger('accepted_value_paisa')->default(0);
            $table->bigInteger('damaged_credit_paisa')->default(0);
            // Batch created for the accepted part; null when
            // everything delivered was damaged.
            $table->foreignId('batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['goods_receipt_id', 'purchase_order_line_id']);
        });

        Schema::create('supplier_credit_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            // credit_grant now; credit_applied/credit_reversed
            // arrive with returns/payments (P3-03b).
            $table->string('entry_type');
            $table->bigInteger('amount_paisa');
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('idempotency_key');
            $table->string('payload_hash')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'supplier_id', 'entry_type']);
        });

        Schema::create('purchase_price_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->bigInteger('unit_cost_micro');
            $table->timestamp('effective_at');
            $table->unsignedBigInteger('goods_receipt_id')->nullable(); // historical reference, no FK: SET NULL would trip the append-only guard
            // Correction rows reference the row they correct;
            // history itself is never updated or deleted.
            $table->unsignedBigInteger('correction_of_id')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'ingredient_id', 'effective_at']);
            $table->index('goods_receipt_id');
        });
        // Immutability at the database level, including bulk
        // query-builder writes that bypass Eloquent events.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_purchase_order_line_snapshot() RETURNS trigger AS $$
                DECLARE
                    parent_status text;
                    parent_ordered_at timestamp;
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        -- Lock the parent first: ordering locks
                        -- the PO row, so this serializes against
                        -- it and re-reads the committed status
                        -- instead of passing on a stale draft.
                        SELECT status INTO parent_status FROM purchase_orders WHERE id = NEW.purchase_order_id FOR UPDATE;
                        IF parent_status IS NULL OR parent_status <> 'draft' THEN
                            RAISE EXCEPTION 'Purchase order lines can only be added to a draft purchase order.';
                        END IF;
                        IF NEW.ordered_milli <= 0 OR NEW.unit_price_micro < 0
                           OR NEW.line_value_paisa <> floor((NEW.ordered_milli::numeric * NEW.unit_price_micro::numeric + 500000000) / 1000000000) THEN
                            RAISE EXCEPTION 'Purchase order line value must equal its immutable price snapshot.';
                        END IF;
                        RETURN NEW;
                    ELSIF TG_OP = 'UPDATE' THEN
                        IF NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                           OR NEW.purchase_order_id IS DISTINCT FROM OLD.purchase_order_id
                           OR NEW.ingredient_id IS DISTINCT FROM OLD.ingredient_id
                           OR NEW.ordered_milli IS DISTINCT FROM OLD.ordered_milli
                           OR NEW.unit_price_micro IS DISTINCT FROM OLD.unit_price_micro
                           OR NEW.line_value_paisa IS DISTINCT FROM OLD.line_value_paisa THEN
                            RAISE EXCEPTION 'Purchase order line snapshots are immutable.';
                        END IF;
                        RETURN NEW;
                    ELSE
                        SELECT status, ordered_at INTO parent_status, parent_ordered_at
                        FROM purchase_orders WHERE id = OLD.purchase_order_id FOR UPDATE;
                        IF parent_status IS NOT NULL
                           AND (parent_status NOT IN ('draft', 'cancelled') OR parent_ordered_at IS NOT NULL) THEN
                            RAISE EXCEPTION 'Lines of an ordered purchase order cannot be deleted.';
                        END IF;
                        RETURN OLD;
                    END IF;
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('CREATE TRIGGER purchase_order_lines_snapshot_guard BEFORE INSERT OR UPDATE OR DELETE ON purchase_order_lines FOR EACH ROW EXECUTE FUNCTION guard_purchase_order_line_snapshot()');
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_purchase_order_immutable() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        IF OLD.status NOT IN ('draft', 'cancelled') OR OLD.ordered_at IS NOT NULL THEN
                            RAISE EXCEPTION 'An ordered purchase order cannot be deleted.';
                        END IF;
                        RETURN OLD;
                    END IF;
                    IF NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                       OR NEW.branch_id IS DISTINCT FROM OLD.branch_id
                       OR NEW.supplier_id IS DISTINCT FROM OLD.supplier_id
                       OR NEW.created_by_membership_id IS DISTINCT FROM OLD.created_by_membership_id
                       OR NEW.create_idempotency_key IS DISTINCT FROM OLD.create_idempotency_key
                       OR NEW.create_payload_hash IS DISTINCT FROM OLD.create_payload_hash
                       OR (OLD.supplier_invoice_no IS NOT NULL AND NEW.supplier_invoice_no IS DISTINCT FROM OLD.supplier_invoice_no)
                       OR (OLD.ordered_by_membership_id IS NOT NULL AND NEW.ordered_by_membership_id IS DISTINCT FROM OLD.ordered_by_membership_id)
                       OR (OLD.ordered_at IS NOT NULL AND NEW.ordered_at IS DISTINCT FROM OLD.ordered_at)
                       OR (OLD.order_idempotency_key IS NOT NULL AND NEW.order_idempotency_key IS DISTINCT FROM OLD.order_idempotency_key)
                       OR (OLD.order_payload_hash IS NOT NULL AND NEW.order_payload_hash IS DISTINCT FROM OLD.order_payload_hash)
                       OR (OLD.cancelled_by_membership_id IS NOT NULL AND NEW.cancelled_by_membership_id IS DISTINCT FROM OLD.cancelled_by_membership_id)
                       OR (OLD.cancelled_at IS NOT NULL AND NEW.cancelled_at IS DISTINCT FROM OLD.cancelled_at)
                       OR (OLD.cancel_reason IS NOT NULL AND NEW.cancel_reason IS DISTINCT FROM OLD.cancel_reason)
                       OR (OLD.cancel_idempotency_key IS NOT NULL AND NEW.cancel_idempotency_key IS DISTINCT FROM OLD.cancel_idempotency_key)
                       OR (OLD.cancel_payload_hash IS NOT NULL AND NEW.cancel_payload_hash IS DISTINCT FROM OLD.cancel_payload_hash) THEN
                        RAISE EXCEPTION 'Purchase order identity and evidence are immutable.';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('CREATE TRIGGER purchase_orders_immutable_guard BEFORE UPDATE OR DELETE ON purchase_orders FOR EACH ROW EXECUTE FUNCTION guard_purchase_order_immutable()');
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_purchasing_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION '% is append-only purchasing evidence.', TG_TABLE_NAME;
                END;
                $$ LANGUAGE plpgsql
                SQL);
            foreach (['goods_receipts', 'goods_receipt_lines', 'supplier_credit_ledger', 'purchase_price_history'] as $table) {
                DB::statement("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION guard_purchasing_append_only()");
            }
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_supplier_identity() RETURNS trigger AS $$
                BEGIN
                    IF NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                       OR NEW.idempotency_key IS DISTINCT FROM OLD.idempotency_key
                       OR NEW.payload_hash IS DISTINCT FROM OLD.payload_hash THEN
                        RAISE EXCEPTION 'Supplier identity is immutable.';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('CREATE TRIGGER suppliers_identity_guard BEFORE UPDATE ON suppliers FOR EACH ROW EXECUTE FUNCTION guard_supplier_identity()');
        } else {
            DB::statement("CREATE TRIGGER purchase_order_lines_snapshot_insert BEFORE INSERT ON purchase_order_lines
                WHEN COALESCE((SELECT status FROM purchase_orders WHERE id = NEW.purchase_order_id), '') <> 'draft'
                  OR NEW.ordered_milli <= 0 OR NEW.unit_price_micro < 0
                  OR (NEW.ordered_milli <= 4000000000 AND NEW.unit_price_micro <= 2000000000
                      AND NEW.line_value_paisa <> (NEW.ordered_milli * NEW.unit_price_micro + 500000000) / 1000000000)
                BEGIN SELECT RAISE(ABORT, 'Purchase order line snapshots are immutable.'); END");
            DB::statement("CREATE TRIGGER purchase_order_lines_snapshot_update BEFORE UPDATE ON purchase_order_lines
                WHEN NEW.tenant_id IS NOT OLD.tenant_id
                  OR NEW.purchase_order_id IS NOT OLD.purchase_order_id
                  OR NEW.ingredient_id IS NOT OLD.ingredient_id
                  OR NEW.ordered_milli IS NOT OLD.ordered_milli
                  OR NEW.unit_price_micro IS NOT OLD.unit_price_micro
                  OR NEW.line_value_paisa IS NOT OLD.line_value_paisa
                BEGIN SELECT RAISE(ABORT, 'Purchase order line snapshots are immutable.'); END");
            DB::statement("CREATE TRIGGER purchase_order_lines_snapshot_delete BEFORE DELETE ON purchase_order_lines
                WHEN COALESCE((SELECT status FROM purchase_orders WHERE id = OLD.purchase_order_id), 'draft') NOT IN ('draft', 'cancelled')
                  OR (SELECT ordered_at FROM purchase_orders WHERE id = OLD.purchase_order_id) IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'Lines of an ordered purchase order cannot be deleted.'); END");
            DB::statement("CREATE TRIGGER purchase_orders_immutable_update BEFORE UPDATE ON purchase_orders
                WHEN NEW.tenant_id IS NOT OLD.tenant_id
                  OR NEW.branch_id IS NOT OLD.branch_id
                  OR NEW.supplier_id IS NOT OLD.supplier_id
                  OR NEW.created_by_membership_id IS NOT OLD.created_by_membership_id
                  OR NEW.create_idempotency_key IS NOT OLD.create_idempotency_key
                  OR NEW.create_payload_hash IS NOT OLD.create_payload_hash
                  OR (OLD.supplier_invoice_no IS NOT NULL AND NEW.supplier_invoice_no IS NOT OLD.supplier_invoice_no)
                  OR (OLD.ordered_by_membership_id IS NOT NULL AND NEW.ordered_by_membership_id IS NOT OLD.ordered_by_membership_id)
                  OR (OLD.ordered_at IS NOT NULL AND NEW.ordered_at IS NOT OLD.ordered_at)
                  OR (OLD.order_idempotency_key IS NOT NULL AND NEW.order_idempotency_key IS NOT OLD.order_idempotency_key)
                  OR (OLD.order_payload_hash IS NOT NULL AND NEW.order_payload_hash IS NOT OLD.order_payload_hash)
                  OR (OLD.cancelled_by_membership_id IS NOT NULL AND NEW.cancelled_by_membership_id IS NOT OLD.cancelled_by_membership_id)
                  OR (OLD.cancelled_at IS NOT NULL AND NEW.cancelled_at IS NOT OLD.cancelled_at)
                  OR (OLD.cancel_reason IS NOT NULL AND NEW.cancel_reason IS NOT OLD.cancel_reason)
                  OR (OLD.cancel_idempotency_key IS NOT NULL AND NEW.cancel_idempotency_key IS NOT OLD.cancel_idempotency_key)
                  OR (OLD.cancel_payload_hash IS NOT NULL AND NEW.cancel_payload_hash IS NOT OLD.cancel_payload_hash)
                BEGIN SELECT RAISE(ABORT, 'Purchase order identity and evidence are immutable.'); END");
            DB::statement("CREATE TRIGGER purchase_orders_immutable_delete BEFORE DELETE ON purchase_orders
                WHEN OLD.status NOT IN ('draft', 'cancelled') OR OLD.ordered_at IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'An ordered purchase order cannot be deleted.'); END");
            foreach (['goods_receipts', 'goods_receipt_lines', 'supplier_credit_ledger', 'purchase_price_history'] as $table) {
                DB::statement("CREATE TRIGGER {$table}_append_only_update BEFORE UPDATE ON {$table}
                    BEGIN SELECT RAISE(ABORT, '{$table} is append-only purchasing evidence.'); END");
                DB::statement("CREATE TRIGGER {$table}_append_only_delete BEFORE DELETE ON {$table}
                    BEGIN SELECT RAISE(ABORT, '{$table} is append-only purchasing evidence.'); END");
            }
            DB::statement("CREATE TRIGGER suppliers_identity_guard BEFORE UPDATE ON suppliers
                WHEN NEW.tenant_id IS NOT OLD.tenant_id
                  OR NEW.idempotency_key IS NOT OLD.idempotency_key
                  OR NEW.payload_hash IS NOT OLD.payload_hash
                BEGIN SELECT RAISE(ABORT, 'Supplier identity is immutable.'); END");
        }
    }

    public function down(): void
    {
        // Destructive-rollback guard, before anything drops:
        // purchasing evidence (receipts, credit, price
        // history, purchase batches, ever-ordered POs) must
        // not be destroyed while the stock and movements it
        // explains survive — duplicate deliveries/invoices
        // and id-reuse evidence corruption would follow.
        $evidence = (Schema::hasTable('goods_receipts') && DB::table('goods_receipts')->exists())
            || (Schema::hasTable('supplier_credit_ledger') && DB::table('supplier_credit_ledger')->exists())
            || (Schema::hasTable('purchase_price_history') && DB::table('purchase_price_history')->exists())
            || (Schema::hasTable('purchase_orders') && DB::table('purchase_orders')
                ->where(fn ($q) => $q->whereNotIn('status', ['draft', 'cancelled'])->orWhereNotNull('ordered_at'))
                ->exists())
            || (Schema::hasTable('stock_batches') && DB::table('stock_batches')
                ->where('source_type', 'purchase')->exists());
        if ($evidence) {
            throw new RuntimeException(
                'Cannot roll back purchasing while receipt, credit, price-history or ordered purchase-order evidence exists: '
                .'dropping it would destroy duplicate-prevention evidence while received stock survives.'
            );
        }
        Schema::dropIfExists('purchase_price_history');
        Schema::dropIfExists('supplier_credit_ledger');
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('suppliers');
        if (DB::connection()->getDriverName() === 'pgsql') {
            // Triggers dropped with their tables above.
            DB::statement('DROP FUNCTION IF EXISTS guard_purchase_order_line_snapshot()');
            DB::statement('DROP FUNCTION IF EXISTS guard_purchase_order_immutable()');
            DB::statement('DROP FUNCTION IF EXISTS guard_purchasing_append_only()');
            DB::statement('DROP FUNCTION IF EXISTS guard_supplier_identity()');
        }
    }
};
