<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->text('pre_deploy_command')->nullable()->after('deploy_command');
            $table->text('post_deploy_command')->nullable()->after('pre_deploy_command');
            $table->text('rollback_command')->nullable()->after('post_deploy_command');
            $table->string('health_check_url')->nullable()->after('rollback_command');
            $table->unsignedBigInteger('deploy_rollback_target_id')->nullable()->after('health_check_url');
            $table->string('release_strategy', 20)->default('in_place')->after('deploy_rollback_target_id');
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn([
                'pre_deploy_command',
                'post_deploy_command',
                'rollback_command',
                'health_check_url',
                'deploy_rollback_target_id',
                'release_strategy',
            ]);
        });
    }
};
