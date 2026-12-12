<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('google_drive_backups', function (Blueprint $table) {
            $table->string('verify_status', 20)->nullable()->after('message');
            $table->text('verify_message')->nullable()->after('verify_status');
            $table->unsignedInteger('verify_tables')->nullable()->after('verify_message');
            $table->timestamp('verified_at')->nullable()->after('verify_tables');
        });
    }

    public function down(): void
    {
        Schema::table('google_drive_backups', function (Blueprint $table) {
            $table->dropColumn(['verify_status', 'verify_message', 'verify_tables', 'verified_at']);
        });
    }
};
