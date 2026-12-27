<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_deploys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->string('requested_by')->nullable();
            $table->text('command')->nullable();
            $table->string('status')->default('running');
            $table->integer('exit_code')->nullable();
            $table->longText('output')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['domain_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_deploys');
    }
};
