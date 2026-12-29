<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-01a: ingredients and immutable recipe versions
 * (docs/PHASE-3-PLAN.md sections 1-2). Additive only.
 * Rollback: drop the new tables and order_items.recipe_version_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_en');
            $table->string('name_bn')->nullable();
            $table->string('canonical_unit'); // g | ml | pcs
            $table->json('display_units')->nullable();
            $table->bigInteger('pack_size_milli')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // '' sentinel for the default variant so the unique index
            // holds on PostgreSQL and SQLite (nulls never collide).
            $table->string('variant_key')->default('');
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'product_id']);
        });

        Schema::create('recipe_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version_no');
            $table->string('status')->default('draft'); // draft|published|superseded
            $table->foreignId('published_by')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            // Snapshot at publish time; null = cost incomplete (no
            // reference cost exists yet, plan section 2.2).
            $table->bigInteger('theoretical_cost_micro')->nullable();
            $table->timestamps();
            $table->unique(['recipe_id', 'version_no']);
            $table->index(['tenant_id', 'status']);
        });

        // Exactly one published version per recipe (plan 2.3).
        DB::statement("CREATE UNIQUE INDEX recipe_versions_one_published ON recipe_versions (recipe_id) WHERE status = 'published'");

        Schema::table('recipes', function (Blueprint $table) {
            $table->foreign('current_version_id')->references('id')->on('recipe_versions')->nullOnDelete();
        });

        Schema::create('recipe_version_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->bigInteger('quantity_milli');
            $table->unsignedInteger('wastage_bp')->default(0);
            $table->boolean('is_optional')->default(false);
            $table->timestamps();
            $table->unique(['recipe_version_id', 'ingredient_id']);
        });

        Schema::create('modifier_recipe_effects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('modifier_id')->constrained()->restrictOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->string('effect_type'); // add | remove
            $table->bigInteger('quantity_milli');
            $table->timestamps();
            $table->unique(['recipe_version_id', 'modifier_id', 'ingredient_id']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            // Snapshot at order confirmation; null = missing recipe.
            $table->foreignId('recipe_version_id')->nullable()->constrained('recipe_versions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recipe_version_id');
        });
        Schema::dropIfExists('modifier_recipe_effects');
        Schema::dropIfExists('recipe_version_lines');
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropForeign(['current_version_id']);
        });
        Schema::dropIfExists('recipe_versions');
        Schema::dropIfExists('recipes');
        Schema::dropIfExists('ingredients');
    }
};
