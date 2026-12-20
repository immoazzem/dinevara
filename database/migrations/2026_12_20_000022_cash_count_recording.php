<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2C final corrective pass (round 4): a cashier's
 * close-out count is recorded (who counted, when) before a
 * manager finalizes the register close, per the spec
 * section 10 "open/count" permission split.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_register_sessions', function (Blueprint $table) {
            $table->foreignId('counted_by')->nullable()->after('counted_cash_minor')
                ->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('counted_at')->nullable()->after('counted_by');
        });
    }

    public function down(): void
    {
        Schema::table('cash_register_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('counted_by');
            $table->dropColumn('counted_at');
        });
    }
};
