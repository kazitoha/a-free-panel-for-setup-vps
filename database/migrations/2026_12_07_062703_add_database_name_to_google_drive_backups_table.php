<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('google_drive_backups', function (Blueprint $table) {
            $table->string('database_name')->nullable()->after('requested_by');

            $table->index(['database_name', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('google_drive_backups', function (Blueprint $table) {
            $table->dropIndex(['database_name', 'id']);
            $table->dropColumn('database_name');
        });
    }
};
