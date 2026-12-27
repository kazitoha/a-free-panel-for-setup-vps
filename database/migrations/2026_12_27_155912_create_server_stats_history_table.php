<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_stats_history', function (Blueprint $table) {
            $table->id();
            $table->decimal('load_1', 8, 2);
            $table->decimal('load_5', 8, 2);
            $table->decimal('load_15', 8, 2);
            $table->decimal('memory_percent', 5, 1);
            $table->decimal('disk_percent', 5, 1);
            $table->timestamp('captured_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_stats_history');
    }
};
