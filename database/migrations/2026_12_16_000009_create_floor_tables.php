<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('zone')->nullable();
            $table->unsignedTinyInteger('seats')->default(4);
            $table->string('qr_token_hash')->nullable();
            $table->string('status_cache')->default('free');
            $table->unsignedInteger('pos_x')->nullable();
            $table->unsignedInteger('pos_y')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['branch_id', 'name']);
            $table->index(['tenant_id', 'branch_id']);
        });

        Schema::create('table_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('table_id')->constrained('tables')->cascadeOnDelete();
            $table->date('business_date');
            $table->string('status')->default('open');
            $table->unsignedTinyInteger('guest_count')->default(2);
            $table->foreignId('opened_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->string('source')->default('staff');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['branch_id', 'table_id', 'status']);
            $table->index(['tenant_id', 'branch_id', 'business_date']);
        });

        Schema::create('table_session_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('table_session_id')->constrained()->cascadeOnDelete();
            $table->string('event');
            $table->foreignId('from_table_id')->nullable()->constrained('tables')->nullOnDelete();
            $table->foreignId('to_table_id')->nullable()->constrained('tables')->nullOnDelete();
            $table->foreignId('actor_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('table_session_events');
        Schema::dropIfExists('table_sessions');
        Schema::dropIfExists('tables');
    }
};
