<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('terminal_commands', function (Blueprint $table) {
            $table->unsignedInteger('timeout_seconds')->nullable()->after('command');
        });
    }

    public function down(): void
    {
        Schema::table('terminal_commands', function (Blueprint $table) {
            $table->dropColumn('timeout_seconds');
        });
    }
};
