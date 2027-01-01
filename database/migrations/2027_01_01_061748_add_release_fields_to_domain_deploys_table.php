<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_deploys', function (Blueprint $table) {
            $table->string('previous_ref')->nullable()->after('command');
            $table->string('release_ref')->nullable()->after('previous_ref');
            $table->unsignedBigInteger('rollback_of_id')->nullable()->after('release_ref');
            $table->boolean('is_rollback')->default(false)->after('rollback_of_id');
            $table->string('release_path')->nullable()->after('is_rollback');
            $table->string('health_status')->nullable()->after('release_path');
            $table->text('health_message')->nullable()->after('health_status');
            $table->timestamp('rolled_back_at')->nullable()->after('health_message');
        });
    }

    public function down(): void
    {
        Schema::table('domain_deploys', function (Blueprint $table) {
            $table->dropColumn([
                'previous_ref',
                'release_ref',
                'rollback_of_id',
                'is_rollback',
                'release_path',
                'health_status',
                'health_message',
                'rolled_back_at',
            ]);
        });
    }
};
