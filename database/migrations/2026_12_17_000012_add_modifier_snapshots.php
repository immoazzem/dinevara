<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_item_modifiers', function (Blueprint $table) {
            $table->string('name_snapshot_bn')->nullable();
        });

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->jsonb('modifiers_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_item_modifiers', function (Blueprint $table) {
            $table->dropColumn('name_snapshot_bn');
        });

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropColumn('modifiers_snapshot');
        });
    }
};
