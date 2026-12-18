<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Database-level duplicate guards (Phase 2B corrective pass):
 * at most one active dining session per table, and at most one
 * open service request per session+type. Partial unique indexes
 * work on PostgreSQL and SQLite; application code treats a
 * violation as "the concurrent winner already exists".
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE UNIQUE INDEX table_sessions_one_active_per_table
            ON table_sessions (table_id)
            WHERE status IN ('open', 'bill_requested', 'settling')");

        DB::statement("CREATE UNIQUE INDEX service_requests_one_open_per_session_type
            ON service_requests (table_session_id, type)
            WHERE status IN ('open', 'acknowledged')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS service_requests_one_open_per_session_type');
        DB::statement('DROP INDEX IF EXISTS table_sessions_one_active_per_table');
    }
};
