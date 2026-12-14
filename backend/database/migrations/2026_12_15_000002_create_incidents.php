<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per problem from the moment it is first seen until it clears. Alerts are sent when an
 * incident opens and (optionally) when it resolves, never once per monitoring run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('email_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('monitoring_mailbox_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('incident_key', 191);
            // Equals incident_key while open: at most one open incident per key.
            $table->string('open_key', 191)->nullable()->unique();
            $table->enum('type', ['INCOMING_FAILED', 'OUTGOING_FAILED', 'CREDENTIALS_REJECTED', 'PROVIDER_FAILURES', 'MONITORING_INFRASTRUCTURE']);
            $table->enum('severity', ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL']);
            $table->string('summary', 500);
            $table->boolean('notified')->default(false); // someone was emailed when it opened
            $table->timestamp('opened_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['incident_key', 'opened_at']);
            $table->index(['project_id', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incidents');
    }
};
