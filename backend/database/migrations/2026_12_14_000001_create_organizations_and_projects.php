<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->text('description')->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps();
        });

        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('timezone', 64)->default('UTC');
            $table->boolean('monitoring_enabled')->default(true);
            $table->time('monitoring_time')->default('09:00:00'); // in the project's timezone
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('next_run_at')->nullable(); // UTC; the scheduler picks projects due
            $table->timestamps();

            $table->unique(['organization_id', 'name']);
            $table->index(['status', 'monitoring_enabled', 'next_run_at']);
        });

        // Super admin is a flag on users; everything else is a membership.
        // org_admin: organization_id set. project_admin: project_id set. viewer: either.
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('role', ['org_admin', 'project_admin', 'viewer']);
            $table->foreignId('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
        Schema::dropIfExists('projects');
        Schema::dropIfExists('organizations');
    }
};
