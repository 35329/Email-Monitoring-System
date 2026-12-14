<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public const DIRECTION = ['PENDING', 'RUNNING', 'PASS', 'FAILED', 'DELAYED', 'INCONCLUSIVE', 'NOT_CONFIGURED'];

    public const OVERALL = ['HEALTHY', 'DEGRADED', 'FAILED', 'UNKNOWN', 'INCONCLUSIVE'];

    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->string('full_name', 150);
            $table->string('department', 100)->nullable();
            $table->string('designation', 100)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps();

            // Target of email_accounts' composite key: an account's employee is always in the
            // account's own project, enforced by the database, not only by validation.
            $table->unique(['id', 'project_id']);
            $table->index(['project_id', 'full_name']);
        });

        Schema::create('email_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->string('email_address', 191); // stored lower-case
            $table->enum('provider', ['hostinger', 'hostgator', 'custom']);
            $table->string('provider_label', 100)->nullable();

            foreach (['smtp', 'imap'] as $p) {
                $table->string("{$p}_hostname", 253);
                $table->unsignedSmallInteger("{$p}_port");
                $table->enum("{$p}_encryption", ['ssl', 'starttls']);
                $table->string("{$p}_username", 191);
                // XChaCha20-Poly1305 ciphertext (App\Support\CredentialCipher). Never returned.
                $table->text("{$p}_password_enc")->nullable();
            }

            $table->string('authentication_method', 20)->default('password');
            $table->unsignedSmallInteger('connection_timeout_s')->default(20);
            $table->unsignedSmallInteger('delivery_timeout_s')->default(300);
            $table->boolean('is_active')->default(true);

            // Latest known state, written by the monitoring engine. History is in monitoring_results.
            $table->enum('incoming_status', self::DIRECTION)->default('NOT_CONFIGURED');
            $table->enum('outgoing_status', self::DIRECTION)->default('NOT_CONFIGURED');
            $table->enum('overall_status', self::OVERALL)->default('UNKNOWN');
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_successful_incoming_at')->nullable();
            $table->timestamp('last_successful_outgoing_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'email_address']);
            $table->foreign(['employee_id', 'project_id'])
                ->references(['id', 'project_id'])->on('employees')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->index(['project_id', 'overall_status']);
            $table->index(['provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_accounts');
        Schema::dropIfExists('employees');
    }
};
