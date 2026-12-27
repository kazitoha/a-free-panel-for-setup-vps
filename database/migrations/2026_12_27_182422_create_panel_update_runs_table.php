<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('panel_update_runs', function (Blueprint $table) {
            $table->id();
            $table->string('requested_by')->nullable();
            $table->string('status', 32)->default('requested');
            $table->string('from_commit', 64)->nullable();
            $table->string('to_commit', 64)->nullable();
            $table->string('current_step', 64)->nullable();
            $table->string('message', 500)->nullable();
            $table->longText('output')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('panel_update_runs');
    }
};
