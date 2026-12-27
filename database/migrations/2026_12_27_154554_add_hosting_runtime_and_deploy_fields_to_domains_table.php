<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->string('app_root')->nullable()->after('document_root');
            $table->boolean('scheduler_enabled')->default(false)->after('php_version');
            $table->boolean('queue_worker_enabled')->default(false)->after('scheduler_enabled');
            $table->json('runtime_state')->nullable()->after('queue_worker_enabled');
            $table->text('deploy_command')->nullable()->after('runtime_state');
            $table->timestamp('deploy_requested_at')->nullable()->after('deploy_command');
            $table->string('deploy_requested_by')->nullable()->after('deploy_requested_at');
            $table->timestamp('deploy_started_at')->nullable()->after('deploy_requested_by');
            $table->timestamp('deploy_finished_at')->nullable()->after('deploy_started_at');
            $table->string('deploy_status')->nullable()->after('deploy_finished_at');
            $table->integer('deploy_exit_code')->nullable()->after('deploy_status');
            $table->longText('deploy_output')->nullable()->after('deploy_exit_code');
            $table->unsignedInteger('deploy_duration_ms')->nullable()->after('deploy_output');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn([
                'app_root',
                'scheduler_enabled',
                'queue_worker_enabled',
                'runtime_state',
                'deploy_command',
                'deploy_requested_at',
                'deploy_requested_by',
                'deploy_started_at',
                'deploy_finished_at',
                'deploy_status',
                'deploy_exit_code',
                'deploy_output',
                'deploy_duration_ms',
            ]);
        });
    }
};
