<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // AWAITING: test messages sent, waiting for them to show up by IMAP (may span passes).
        DB::statement("ALTER TABLE monitoring_jobs MODIFY status ENUM('QUEUED','RUNNING','AWAITING','DONE','FAILED','CANCELLED') NOT NULL DEFAULT 'QUEUED'");

        Schema::table('delivery_events', function (Blueprint $table) {
            $table->foreignId('job_id')->nullable()->after('run_id')->constrained('monitoring_jobs')->nullOnDelete();
            // When to stop waiting: smtp_accepted_at + the account's delivery timeout.
            $table->timestamp('deadline_at')->nullable()->after('delivered_at');
            $table->timestamp('last_checked_at')->nullable()->after('deadline_at');
            // Sanitized failure details (never credentials), turned into a diagnostic at the end.
            $table->json('failure')->nullable()->after('error_summary');
            $table->index(['delivery_status', 'deadline_at']);
        });

        Schema::table('monitoring_mailboxes', function (Blueprint $table) {
            $table->string('last_error', 500)->nullable()->after('last_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('monitoring_mailboxes', fn (Blueprint $t) => $t->dropColumn('last_error'));
        Schema::table('delivery_events', function (Blueprint $table) {
            $table->dropIndex(['delivery_status', 'deadline_at']);
            $table->dropConstrainedForeignId('job_id');
            $table->dropColumn(['deadline_at', 'last_checked_at', 'failure']);
        });
        DB::statement("ALTER TABLE monitoring_jobs MODIFY status ENUM('QUEUED','RUNNING','DONE','FAILED','CANCELLED') NOT NULL DEFAULT 'QUEUED'");
    }
};
