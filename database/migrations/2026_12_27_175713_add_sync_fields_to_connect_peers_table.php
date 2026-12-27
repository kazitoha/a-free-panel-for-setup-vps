<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connect_peers', function (Blueprint $table) {
            $table->string('sync_status', 32)->nullable()->after('last_error');
            $table->text('sync_plan')->nullable()->after('sync_status');
            $table->json('sync_steps')->nullable()->after('sync_plan');
            $table->text('sync_error')->nullable()->after('sync_steps');
            $table->timestamp('sync_started_at')->nullable()->after('sync_error');
            $table->timestamp('sync_finished_at')->nullable()->after('sync_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('connect_peers', function (Blueprint $table) {
            $table->dropColumn([
                'sync_status',
                'sync_plan',
                'sync_steps',
                'sync_error',
                'sync_started_at',
                'sync_finished_at',
            ]);
        });
    }
};
