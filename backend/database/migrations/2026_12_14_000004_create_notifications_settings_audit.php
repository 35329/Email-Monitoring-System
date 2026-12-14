<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public const NOTIFICATION_TYPES = [
        'ACCOUNT_FAILED', 'INCOMING_FAILED', 'OUTGOING_FAILED', 'CREDENTIALS_REJECTED',
        'PROVIDER_FAILURES', 'MONITORING_INFRASTRUCTURE', 'RECOVERED', 'DAILY_REPORT',
    ];

    public function up(): void
    {
        Schema::create('notification_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipient', 191);
            $table->enum('notification_type', self::NOTIFICATION_TYPES);
            // Same key = same incident: used to send one alert per incident, not one per run.
            $table->string('incident_key', 191)->nullable();
            $table->string('subject', 255);
            $table->text('body')->nullable();
            $table->enum('status', ['PENDING', 'SENT', 'FAILED', 'SUPPRESSED'])->default('PENDING');
            $table->string('error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'created_at']);
            $table->index(['incident_key']);
            $table->index(['status']);
        });

        Schema::create('project_notification_settings', function (Blueprint $table) {
            $table->foreignId('project_id')->primary()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->json('recipients');
            $table->json('types');
            $table->enum('min_severity', ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'])->default('MEDIUM');
            $table->boolean('daily_report')->default(true);
            $table->timestamps();
        });

        // The mailbox that receives outgoing tests and sends incoming tests. project_id NULL:
        // shared by all projects without their own.
        Schema::create('monitoring_mailboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->string('email_address', 191);
            foreach (['smtp', 'imap'] as $p) {
                $table->string("{$p}_hostname", 253);
                $table->unsignedSmallInteger("{$p}_port");
                $table->enum("{$p}_encryption", ['ssl', 'starttls']);
                $table->string("{$p}_username", 191);
                $table->text("{$p}_password_enc")->nullable();
            }
            $table->enum('status', ['OK', 'FAILING', 'UNTESTED'])->default('UNTESTED');
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->json('value');
            $table->timestamp('updated_at')->nullable();
        });

        // Who changed what. Metadata never holds passwords (App\Support\Audit strips them).
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 64);
            $table->string('subject_type', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('app_settings');
        Schema::dropIfExists('monitoring_mailboxes');
        Schema::dropIfExists('project_notification_settings');
        Schema::dropIfExists('notification_logs');
    }
};
