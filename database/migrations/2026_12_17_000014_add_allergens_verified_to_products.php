<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Distinguishes "checked, no listed allergens" from "not
            // checked yet". Missing allergen data must never read as
            // allergen-free on the public menu.
            $table->boolean('allergens_verified')->default(false)->after('allergens');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('allergens_verified');
        });
    }
};
