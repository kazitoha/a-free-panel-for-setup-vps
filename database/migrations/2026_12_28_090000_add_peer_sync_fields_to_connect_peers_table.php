<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connect_peers', function (Blueprint $table) {
            $table->string('peer_sync_status', 32)->nullable()->after('sync_finished_at');
            $table->text('peer_sync_error')->nullable()->after('peer_sync_status');
            $table->json('peer_sync_steps')->nullable()->after('peer_sync_error');
            $table->timestamp('peer_sync_at')->nullable()->after('peer_sync_steps');
        });
    }

    public function down(): void
    {
        Schema::table('connect_peers', function (Blueprint $table) {
            $table->dropColumn([
                'peer_sync_status',
                'peer_sync_error',
                'peer_sync_steps',
                'peer_sync_at',
            ]);
        });
    }
};
