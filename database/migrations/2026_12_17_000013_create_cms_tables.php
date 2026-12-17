<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_contents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('section_key', 64);
            $table->string('locale', 5)->default('bn');
            $table->jsonb('content')->default('{}');
            $table->boolean('is_published')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'section_key', 'locale']);
        });

        Schema::create('site_content_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_content_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('revision_no');
            $table->jsonb('content');
            $table->string('change_note')->nullable();
            $table->foreignId('edited_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['site_content_id', 'revision_no']);
        });

        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('disk', 32)->default('public');
            $table->string('path');
            $table->string('mime', 128);
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->jsonb('variants')->nullable();
            $table->string('alt_en')->nullable();
            $table->string('alt_bn')->nullable();
            $table->foreignId('uploaded_by_membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media');
        Schema::dropIfExists('site_content_revisions');
        Schema::dropIfExists('site_contents');
    }
};
