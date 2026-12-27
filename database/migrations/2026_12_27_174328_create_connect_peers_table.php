<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_peers', function (Blueprint $table) {
            $table->id();
            $table->string('installation_id', 64)->unique();
            $table->string('label')->default('');
            $table->string('url');
            $table->string('role', 20);
            $table->string('status', 32)->default('awaiting_permission');
            $table->text('peer_secret');
            $table->json('permissions')->nullable();
            $table->json('peer_permissions')->nullable();
            $table->json('remote_inventory')->nullable();
            $table->timestamp('local_approved_at')->nullable();
            $table->timestamp('peer_approved_at')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_peers');
    }
};
