<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2C corrective pass guards:
 * - invoices.loyalty_customer_id pins earn/redeem to one explicit
 *   customer (shared tables no longer attribute points arbitrarily).
 * - loyalty_transactions.refund_id ties refund reversals to the
 *   refund that caused them.
 * - a partial unique index makes "earn once per invoice" a database
 *   guarantee instead of a check-then-insert race.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('loyalty_customer_id')->nullable()->after('order_id')
                ->constrained('customers')->nullOnDelete();
        });

        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->foreignId('refund_id')->nullable()->after('invoice_id')
                ->constrained('refunds')->nullOnDelete();
        });

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement("CREATE UNIQUE INDEX loyalty_transactions_one_earn_per_invoice ON loyalty_transactions (invoice_id) WHERE reason = 'earn' AND invoice_id IS NOT NULL");
            DB::statement("CREATE UNIQUE INDEX loyalty_transactions_one_redeem_per_invoice ON loyalty_transactions (invoice_id) WHERE reason = 'redeem' AND invoice_id IS NOT NULL");
            DB::statement("CREATE UNIQUE INDEX loyalty_transactions_one_void_refund_per_invoice ON loyalty_transactions (invoice_id) WHERE reason = 'void_refund' AND invoice_id IS NOT NULL");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS loyalty_transactions_one_earn_per_invoice');
            DB::statement('DROP INDEX IF EXISTS loyalty_transactions_one_redeem_per_invoice');
            DB::statement('DROP INDEX IF EXISTS loyalty_transactions_one_void_refund_per_invoice');
        }

        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refund_id');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('loyalty_customer_id');
        });
    }
};
