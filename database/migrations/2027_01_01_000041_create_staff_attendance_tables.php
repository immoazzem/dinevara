<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 P3-05a staff operations core (plan section 9):
 * planned shifts, attendance sessions (one per clock-in/out
 * pair) and immutable clock events. Attendance is derived
 * from sessions/events; events are never edited (append-only
 * trigger on PostgreSQL, model guard everywhere).
 *
 * At most one OPEN attendance session per membership is
 * enforced by a partial unique index in the database, not
 * only by application checks. A shift belongs to the business
 * date of its start (branch cutoff), so an overnight shift
 * and its after-midnight clock-out stay on one business date.
 *
 * Rollback refuses while attendance evidence exists: dropping
 * the tables would destroy the clock history payroll exports
 * and correction adjustments (later slice) layer over.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shifts')) {
            Schema::create('shifts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained()->restrictOnDelete();
                $table->foreignId('membership_id')->constrained('tenant_memberships')->restrictOnDelete();
                $table->date('business_date');
                $table->timestamp('planned_start_at');
                $table->timestamp('planned_end_at');
                $table->string('status')->default('scheduled'); // scheduled | cancelled
                // Historical attribution, no FK (evidence pattern).
                $table->unsignedBigInteger('created_by_membership_id')->nullable();
                $table->unsignedBigInteger('cancelled_by_membership_id')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancellation_reason')->nullable();
                $table->string('idempotency_key');
                $table->char('payload_hash', 64);
                $table->timestamps();
                $table->unique(['tenant_id', 'idempotency_key']);
                $table->index(['tenant_id', 'membership_id', 'planned_start_at'], 'shifts_membership_start_idx');
                $table->index(['tenant_id', 'branch_id', 'business_date'], 'shifts_branch_date_idx');
            });
        }

        if (! Schema::hasTable('attendance_sessions')) {
            Schema::create('attendance_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained()->restrictOnDelete();
                $table->foreignId('membership_id')->constrained('tenant_memberships')->restrictOnDelete();
                $table->foreignId('shift_id')->nullable()->constrained()->restrictOnDelete();
                $table->date('business_date');
                $table->string('status')->default('open'); // open | closed
                $table->timestamp('clocked_in_at');
                $table->timestamp('clocked_out_at')->nullable();
                $table->string('clock_in_idempotency_key');
                $table->char('clock_in_payload_hash', 64);
                $table->string('clock_out_idempotency_key')->nullable();
                $table->char('clock_out_payload_hash', 64)->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'clock_in_idempotency_key']);
                $table->unique(['tenant_id', 'clock_out_idempotency_key']);
                $table->index(['tenant_id', 'branch_id', 'business_date'], 'attendance_branch_date_idx');
                $table->index(['tenant_id', 'membership_id', 'business_date'], 'attendance_membership_date_idx');
            });
        }

        // Plan 9 session uniqueness: one open session per
        // membership, enforced by the database. Partial unique
        // indexes exist on PostgreSQL and SQLite alike.
        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS attendance_sessions_one_open_idx ON attendance_sessions (membership_id) WHERE status = 'open'");

        if (! Schema::hasTable('clock_events')) {
            Schema::create('clock_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained()->restrictOnDelete();
                // Historical attribution, no FK: the event must
                // survive membership deletion unchanged.
                $table->unsignedBigInteger('membership_id');
                $table->foreignId('attendance_session_id')->constrained()->restrictOnDelete();
                $table->string('event_type'); // in | out
                $table->timestamp('occurred_at');
                $table->unsignedBigInteger('recorded_by_membership_id')->nullable();
                $table->string('idempotency_key');
                $table->char('payload_hash', 64);
                $table->timestamps();
                $table->unique(['tenant_id', 'idempotency_key']);
                $table->index(['tenant_id', 'membership_id', 'occurred_at'], 'clock_events_membership_idx');
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_clock_events_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'clock_events rows are append-only attendance evidence.';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::statement('DROP TRIGGER IF EXISTS clock_events_append_only ON clock_events');
            DB::statement('CREATE TRIGGER clock_events_append_only BEFORE UPDATE OR DELETE ON clock_events FOR EACH ROW EXECUTE FUNCTION guard_clock_events_append_only()');
        }
    }

    public function down(): void
    {
        foreach (['clock_events', 'attendance_sessions', 'shifts'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException(
                    "Cannot roll back staff attendance while {$table} evidence exists.",
                );
            }
        }

        if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasTable('clock_events')) {
            DB::statement('DROP TRIGGER IF EXISTS clock_events_append_only ON clock_events');
            DB::statement('DROP FUNCTION IF EXISTS guard_clock_events_append_only()');
        }
        Schema::dropIfExists('clock_events');
        Schema::dropIfExists('attendance_sessions');
        Schema::dropIfExists('shifts');
    }
};
