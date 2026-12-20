<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('phone', 20);
            $table->unsignedSmallInteger('party_size');
            $table->timestamp('reserved_for');
            $table->string('status', 20)->default('confirmed');
            $table->foreignId('table_id')->nullable()->constrained('tables')->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->string('manage_token', 64)->unique();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['branch_id', 'reserved_for']);
        });

        Schema::create('waitlist_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('phone', 20);
            $table->unsignedSmallInteger('party_size');
            $table->string('status', 20)->default('waiting');
            $table->unsignedSmallInteger('quoted_wait_minutes')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->foreignId('seated_table_session_id')->nullable()->constrained('table_sessions')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('table_sessions', function (Blueprint $table) {
            $table->foreignId('reservation_id')->nullable()->after('table_id')
                ->constrained()->nullOnDelete();
        });

        // SQLite rebuilds the table when adding a foreign key and
        // drops the partial predicate from the one-active-session
        // index, turning it into a plain unique index. Recreate it
        // with its predicate on every driver.
        DB::statement('DROP INDEX IF EXISTS table_sessions_one_active_per_table');
        DB::statement("CREATE UNIQUE INDEX table_sessions_one_active_per_table
            ON table_sessions (table_id)
            WHERE status IN ('open', 'bill_requested', 'settling')");
    }

    public function down(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reservation_id');
        });
        Schema::dropIfExists('waitlist_entries');
        Schema::dropIfExists('reservations');
    }
};
