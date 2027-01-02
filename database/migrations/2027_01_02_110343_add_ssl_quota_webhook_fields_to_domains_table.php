<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->string('ssl_mode', 20)->default('auto');
            $table->unsignedInteger('disk_quota_mb')->nullable();
            $table->unsignedInteger('traffic_quota_mb')->nullable();
            $table->unsignedBigInteger('disk_used_bytes')->default(0);
            $table->unsignedBigInteger('traffic_used_bytes')->default(0);
            $table->timestamp('metrics_updated_at')->nullable();
            $table->string('deploy_webhook_token', 80)->nullable()->unique();
            $table->boolean('auto_deploy_enabled')->default(false);
            $table->string('deploy_branch', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropUnique(['deploy_webhook_token']);
            $table->dropColumn([
                'ssl_mode',
                'disk_quota_mb',
                'traffic_quota_mb',
                'disk_used_bytes',
                'traffic_used_bytes',
                'metrics_updated_at',
                'deploy_webhook_token',
                'auto_deploy_enabled',
                'deploy_branch',
            ]);
        });
    }
};
