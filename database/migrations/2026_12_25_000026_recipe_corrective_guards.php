<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PR #44 corrective: one recipe per (tenant, product, variant) at
 * the database level, and published/superseded recipe children
 * immutable at the database level — including inserts, reparenting
 * (original and target), and bulk query-builder writes that bypass
 * Eloquent model events. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->unique(['tenant_id', 'product_id', 'variant_key'], 'recipes_tenant_product_variant_unique');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_recipe_child_immutable() RETURNS trigger AS $$
                DECLARE
                    old_status text;
                    new_status text;
                BEGIN
                    IF TG_OP IN ('UPDATE', 'DELETE') THEN
                        SELECT status INTO old_status FROM recipe_versions WHERE id = OLD.recipe_version_id;
                        IF old_status IS NOT NULL AND old_status <> 'draft' THEN
                            RAISE EXCEPTION 'Children of a % recipe version are immutable.', old_status;
                        END IF;
                    END IF;
                    IF TG_OP IN ('INSERT', 'UPDATE') THEN
                        SELECT status INTO new_status FROM recipe_versions WHERE id = NEW.recipe_version_id;
                        IF new_status IS NULL OR new_status <> 'draft' THEN
                            RAISE EXCEPTION 'Children can only be written to a draft recipe version.';
                        END IF;
                        RETURN NEW;
                    END IF;
                    RETURN OLD;
                END;
                $$ LANGUAGE plpgsql
                SQL);
            foreach (['recipe_version_lines', 'modifier_recipe_effects'] as $table) {
                DB::statement("CREATE TRIGGER {$table}_immutable_guard BEFORE INSERT OR UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION guard_recipe_child_immutable()");
            }
        } else {
            foreach (['recipe_version_lines', 'modifier_recipe_effects'] as $table) {
                DB::statement("CREATE TRIGGER {$table}_immutable_insert BEFORE INSERT ON {$table}
                    WHEN COALESCE((SELECT status FROM recipe_versions WHERE id = NEW.recipe_version_id), '') <> 'draft'
                    BEGIN SELECT RAISE(ABORT, 'Children can only be written to a draft recipe version.'); END");
                DB::statement("CREATE TRIGGER {$table}_immutable_update BEFORE UPDATE ON {$table}
                    WHEN COALESCE((SELECT status FROM recipe_versions WHERE id = OLD.recipe_version_id), 'draft') <> 'draft'
                      OR COALESCE((SELECT status FROM recipe_versions WHERE id = NEW.recipe_version_id), '') <> 'draft'
                    BEGIN SELECT RAISE(ABORT, 'Children of a published recipe version are immutable.'); END");
                DB::statement("CREATE TRIGGER {$table}_immutable_delete BEFORE DELETE ON {$table}
                    WHEN COALESCE((SELECT status FROM recipe_versions WHERE id = OLD.recipe_version_id), 'draft') <> 'draft'
                    BEGIN SELECT RAISE(ABORT, 'Children of a published recipe version are immutable.'); END");
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            foreach (['recipe_version_lines', 'modifier_recipe_effects'] as $table) {
                DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_guard ON {$table}");
            }
            DB::statement('DROP FUNCTION IF EXISTS guard_recipe_child_immutable()');
        } else {
            foreach (['recipe_version_lines', 'modifier_recipe_effects'] as $table) {
                foreach (['insert', 'update', 'delete'] as $op) {
                    DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_{$op}");
                }
            }
        }

        Schema::table('recipes', function (Blueprint $table) {
            $table->dropUnique('recipes_tenant_product_variant_unique');
        });
    }
};
