<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QA round 4 historical lineage: a voided invoice that was
 * consumed by an exact reissue, or deliberately superseded by
 * an explicit-override repricing, points at the invoice that
 * replaced it. Only non-superseded voided invoices are
 * candidates for historical reissue, so an obsolete discount
 * can never be resurrected after a deliberate repricing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('superseded_by_invoice_id')->nullable()->after('loyalty_customer_id')
                ->constrained('invoices')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('superseded_by_invoice_id');
        });
    }
};
