<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public const DIRECTION = ['PENDING', 'RUNNING', 'PASS', 'FAILED', 'DELAYED', 'INCONCLUSIVE', 'NOT_CONFIGURED'];

    public const OVERALL = ['HEALTHY', 'DEGRADED', 'FAILED', 'UNKNOWN', 'INCONCLUSIVE'];

    public const CATEGORY = [
        'HEALTHY', 'AUTHENTICATION_FAILURE', 'DNS_FAILURE', 'CONNECTION_FAILURE', 'TLS_FAILURE',
        'SMTP_FAILURE', 'IMAP_FAILURE', 'DELIVERY_FAILURE', 'MAILBOX_UNAVAILABLE', 'MAILBOX_FULL',
        'CONFIGURATION_ERROR', 'TEMPORARY_PROVIDER_FAILURE', 'RATE_LIMITED',
        'MONITORING_INFRASTRUCTURE_FAILURE', 'NOT_CONFIGURED', 'UNKNOWN_ERROR',
    ];

    public const LEVEL = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'];

    public function up(): void
    {
        Schema::create('monitoring_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->enum('run_type', ['scheduled', 'manual']);
            $table->enum('status', ['QUEUED', 'RUNNING', 'COMPLETED', 'PARTIAL', 'FAILED'])->default('QUEUED');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('total_accounts')->default(0);
            $table->unsignedInteger('passed_accounts')->default(0);
            $table->unsignedInteger('failed_accounts')->default(0);
            $table->unsignedInteger('inconclusive_accounts')->default(0);
            $table->unsignedInteger('pending_accounts')->default(0);
            // Equals project_id while QUEUED/RUNNING, NULL afterwards. The unique index makes
            // "one active project-wide run per project" a database guarantee (NULLs don't clash).
            $table->unsignedBigInteger('active_project_id')->nullable()->unique();
            $table->timestamps();

            $table->index(['project_id', 'created_at']);
            $table->index(['status']);
        });

        // The work queue. The cron worker claims rows with SELECT ... FOR UPDATE SKIP LOCKED
        // (or GET_LOCK where SKIP LOCKED is missing). No Redis, no Celery.
        Schema::create('monitoring_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('monitoring_runs')->cascadeOnDelete();
            $table->foreignId('email_account_id')->constrained()->restrictOnDelete();
            $table->enum('job_type', ['incoming', 'outgoing', 'full']);
            $table->enum('status', ['QUEUED', 'RUNNING', 'DONE', 'FAILED', 'CANCELLED'])->default('QUEUED');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at')->useCurrent();
            $table->timestamp('locked_at')->nullable();
            $table->string('locked_by', 64)->nullable();
            // Equals email_account_id while QUEUED/RUNNING: at most one active job per account.
            $table->unsignedBigInteger('active_account_id')->nullable()->unique();
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'available_at']);
        });

        Schema::create('diagnostics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('email_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('monitoring_run_id')->nullable()->constrained('monitoring_runs')->nullOnDelete();
            $table->string('test_id', 64)->nullable();
            $table->enum('protocol', ['SMTP', 'IMAP', 'DNS', 'TLS', 'SYSTEM']);
            $table->string('operation', 150);
            $table->string('error_stage', 150);
            $table->enum('category', self::CATEGORY);
            $table->enum('status', ['FAILED', 'DELAYED', 'INCONCLUSIVE']);
            $table->enum('certainty', ['CONFIRMED', 'SUSPECTED', 'TEMPORARY', 'INCONCLUSIVE']);
            $table->enum('severity', self::LEVEL);
            $table->enum('confidence', ['LOW', 'MEDIUM', 'HIGH']);
            $table->boolean('retry_recommended')->default(false);
            $table->text('explanation');
            $table->json('possible_causes');
            $table->text('recommended_action');
            $table->json('technical'); // sanitized: never contains credentials
            $table->timestamps();

            $table->index(['project_id', 'created_at']);
            $table->index(['email_account_id', 'created_at']);
            $table->index(['category']);
        });

        Schema::create('monitoring_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('monitoring_runs')->restrictOnDelete();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('email_account_id')->constrained()->restrictOnDelete();
            $table->enum('incoming_status', self::DIRECTION);
            $table->enum('outgoing_status', self::DIRECTION);
            $table->enum('overall_status', self::OVERALL);
            $table->unsignedInteger('incoming_response_ms')->nullable();
            $table->unsignedInteger('outgoing_response_ms')->nullable();
            $table->foreignId('incoming_diagnostic_id')->nullable()->constrained('diagnostics')->nullOnDelete();
            $table->foreignId('outgoing_diagnostic_id')->nullable()->constrained('diagnostics')->nullOnDelete();
            $table->timestamp('tested_at');
            $table->timestamps();

            $table->unique(['run_id', 'email_account_id']);
            $table->index(['email_account_id', 'tested_at']);
            $table->index(['project_id', 'tested_at']);
        });

        Schema::create('delivery_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('email_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('monitoring_runs')->nullOnDelete();
            $table->string('test_id', 64)->unique(); // also in the test message; IMAP searches for it
            $table->enum('direction', ['incoming', 'outgoing']);
            $table->string('sender', 191);
            $table->string('recipient', 191);
            $table->string('message_id', 255)->nullable();
            $table->enum('delivery_status', [
                'QUEUED', 'SMTP_CONNECTED', 'AUTHENTICATED', 'SMTP_ACCEPTED', 'DELIVERY_PENDING',
                'DELIVERED', 'DELAYED', 'BOUNCED', 'FAILED', 'INCONCLUSIVE',
            ])->default('QUEUED');
            $table->string('smtp_response_code', 3)->nullable();
            $table->string('enhanced_status_code', 16)->nullable();
            $table->timestamp('smtp_accepted_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->decimal('delivery_seconds', 8, 1)->nullable();
            $table->string('error_summary', 500)->nullable();
            $table->timestamps();

            $table->index(['email_account_id', 'created_at']);
            $table->index(['project_id', 'created_at']);
            $table->index(['delivery_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_events');
        Schema::dropIfExists('monitoring_results');
        Schema::dropIfExists('diagnostics');
        Schema::dropIfExists('monitoring_jobs');
        Schema::dropIfExists('monitoring_runs');
    }
};
