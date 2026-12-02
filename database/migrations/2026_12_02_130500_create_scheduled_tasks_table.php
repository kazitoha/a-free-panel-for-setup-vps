<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('command');
            $table->string('cron_expression');
            $table->string('timezone')->default('Asia/Dhaka');
            $table->boolean('is_active')->default(true);
            $table->timestamp('requested_at')->nullable();
            $table->string('requested_by')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('last_finished_at')->nullable();
            $table->string('last_status')->nullable();
            $table->integer('last_exit_code')->nullable();
            $table->text('last_output')->nullable();
            $table->unsignedInteger('last_duration_ms')->nullable();
            $table->unsignedInteger('run_count')->default(0);
            $table->timestamps();

            $table->index(['is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_tasks');
    }
};
