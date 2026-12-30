<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
 * Rollback drops only the purchasing tables: batches and
 * movements created by receipts stand on their own (source
 * link is a plain id), so populated rollback loses the
 * purchasing paperwork, never physical stock.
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
            $table->foreignId('created_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->foreignId('ordered_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->foreignId('cancelled_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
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
            $table->foreignId('received_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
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
            $table->foreignId('goods_receipt_id')->nullable()->constrained()->nullOnDelete();
            // Correction rows reference the row they correct;
            // history itself is never updated or deleted.
            $table->unsignedBigInteger('correction_of_id')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'ingredient_id', 'effective_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_price_history');
        Schema::dropIfExists('supplier_credit_ledger');
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('suppliers');
    }
};
