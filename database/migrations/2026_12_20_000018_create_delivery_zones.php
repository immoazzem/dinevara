<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name_en', 120);
            $table->string('name_bn', 120)->nullable();
            $table->unsignedInteger('fee_minor')->default(0);
            $table->unsignedInteger('min_order_minor')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('delivery_zone_id')->nullable()->after('customer_id')
                ->constrained()->nullOnDelete();
            $table->unsignedInteger('delivery_fee_minor')->default(0)->after('delivery_zone_id');
            $table->string('delivery_address', 500)->nullable()->after('delivery_fee_minor');
            $table->string('tracking_token', 64)->nullable()->unique()->after('delivery_address');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedInteger('delivery_fee_minor')->default(0)->after('vat_minor');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('delivery_fee_minor');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_zone_id');
            $table->dropColumn(['delivery_fee_minor', 'delivery_address', 'tracking_token']);
        });
        Schema::dropIfExists('delivery_zones');
    }
};
