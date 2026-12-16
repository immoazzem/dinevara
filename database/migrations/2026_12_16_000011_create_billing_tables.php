<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('table_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->date('business_date');
            $table->unsignedInteger('invoice_no');
            $table->string('status')->default('issued');
            $table->unsignedBigInteger('subtotal_minor');
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('service_charge_minor')->default(0);
            $table->unsignedBigInteger('vat_minor')->default(0);
            $table->unsignedBigInteger('total_minor');
            $table->unsignedBigInteger('paid_minor_cache')->default(0);
            $table->unsignedBigInteger('balance_minor_cache')->default(0);
            $table->timestamp('issued_at');
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->string('tenant_name_snapshot');
            $table->string('branch_name_snapshot');
            $table->string('currency_snapshot')->default('BDT');
            $table->unsignedInteger('vat_rate_snapshot')->default(0);
            $table->string('vat_mode_snapshot')->default('exclusive');
            $table->unsignedInteger('service_charge_rate_snapshot')->default(0);
            $table->string('customer_label_snapshot')->nullable();
            $table->string('receipt_footer_snapshot')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['branch_id', 'business_date', 'invoice_no']);
            $table->index(['tenant_id', 'branch_id', 'business_date']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description_snapshot');
            $table->unsignedInteger('qty');
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('line_total_minor');
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('vat_minor')->default(0);
            $table->timestamps();
        });

        Schema::create('cash_registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('cash_register_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_register_id')->constrained()->cascadeOnDelete();
            $table->date('business_date');
            $table->foreignId('opened_by')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->unsignedBigInteger('opening_float_minor')->default(0);
            $table->foreignId('closed_by')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->bigInteger('expected_cash_minor')->nullable();
            $table->unsignedBigInteger('counted_cash_minor')->nullable();
            $table->bigInteger('variance_minor')->nullable();
            $table->string('status')->default('open');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['tenant_id', 'branch_id', 'business_date']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_register_session_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method');
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('tendered_minor')->nullable();
            $table->unsignedBigInteger('change_minor')->nullable();
            $table->string('reference')->nullable();
            $table->string('status')->default('captured');
            $table->foreignId('received_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('received_at');
            $table->date('business_date');
            $table->string('idempotency_key');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'branch_id', 'business_date']);
        });

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('allocated_at');
            $table->string('idempotency_key');
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->unique(['payment_id', 'invoice_id', 'idempotency_key']);
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_id')->constrained();
            $table->foreignId('invoice_id')->constrained();
            $table->unsignedBigInteger('amount_minor');
            $table->string('reason_code');
            $table->foreignId('approved_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->string('status')->default('requested');
            $table->foreignId('cash_register_session_id')->nullable()->constrained()->nullOnDelete();
            $table->string('idempotency_key');
            $table->unsignedBigInteger('original_payment_amount_snapshot');
            $table->unsignedBigInteger('original_invoice_total_snapshot');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_register_session_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->unsignedBigInteger('amount_minor');
            $table->string('reason');
            $table->string('actor')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('cash_register_sessions');
        Schema::dropIfExists('cash_registers');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
    }
};
