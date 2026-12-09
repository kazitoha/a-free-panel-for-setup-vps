<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caddy_config_changes', function (Blueprint $table) {
            $table->id();
            $table->string('target_path');
            $table->string('draft_path');
            $table->string('requested_by');
            $table->string('status')->default('requested');
            $table->text('message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caddy_config_changes');
    }
};
