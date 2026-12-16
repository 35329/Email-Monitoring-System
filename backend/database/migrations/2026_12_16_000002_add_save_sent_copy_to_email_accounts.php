<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Opt-in, off by default: the only case where the platform writes to an employee mailbox.
        Schema::table('email_accounts', function (Blueprint $table) {
            $table->boolean('save_sent_copy')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('email_accounts', function (Blueprint $table) {
            $table->dropColumn('save_sent_copy');
        });
    }
};
