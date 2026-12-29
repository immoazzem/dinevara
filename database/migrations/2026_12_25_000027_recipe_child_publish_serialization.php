<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PR #44 corrective (remaining P1): serialize recipe child
 * mutation against publication. The 000026 trigger read the
 * parent status without locking, so a child UPDATE/INSERT could
 * pass the draft check, publish could commit, and the child
 * mutation then committed into a published version.
 *
 * The trigger now locks the parent version row(s)
 * SELECT ... FOR UPDATE — both parents on reparent, in
 * deterministic id order — before checking status. Publication
 * (RecipeActions::publish) already locks the version row
 * FOR UPDATE, so the two paths serialize on the same row:
 * a mutation either commits before publication (and is part of
 * the published composition) or waits, re-reads the published
 * status under READ COMMITTED, and is rejected. SQLite needs
 * no change: its single-writer lock already serializes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION guard_recipe_child_immutable() RETURNS trigger AS $$
            DECLARE
                parent_id bigint;
                parent_status text;
                old_status text;
                new_status text;
            BEGIN
                -- Lock every affected parent first, lowest id first,
                -- so concurrent reparents cannot deadlock and a
                -- concurrent publish (which locks the version row)
                -- serializes against this mutation.
                FOR parent_id IN
                    SELECT DISTINCT pid FROM unnest(ARRAY[
                        CASE WHEN TG_OP IN ('UPDATE', 'DELETE') THEN OLD.recipe_version_id END,
                        CASE WHEN TG_OP IN ('INSERT', 'UPDATE') THEN NEW.recipe_version_id END
                    ]) AS pid WHERE pid IS NOT NULL ORDER BY pid
                LOOP
                    SELECT status INTO parent_status FROM recipe_versions WHERE id = parent_id FOR UPDATE;
                    IF parent_id = OLD.recipe_version_id AND TG_OP IN ('UPDATE', 'DELETE') THEN
                        old_status := parent_status;
                    END IF;
                    IF TG_OP IN ('INSERT', 'UPDATE') AND parent_id = NEW.recipe_version_id THEN
                        new_status := parent_status;
                    END IF;
                END LOOP;
                IF TG_OP IN ('UPDATE', 'DELETE') AND old_status IS NOT NULL AND old_status <> 'draft' THEN
                    RAISE EXCEPTION 'Children of a % recipe version are immutable.', old_status;
                END IF;
                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    IF new_status IS NULL OR new_status <> 'draft' THEN
                        RAISE EXCEPTION 'Children can only be written to a draft recipe version.';
                    END IF;
                    RETURN NEW;
                END IF;
                RETURN OLD;
            END;
            $$ LANGUAGE plpgsql
            SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // Restore the 000026 (unlocked) function body.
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
    }
};
