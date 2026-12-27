<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_restores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('local_backup_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type');
            $table->string('target');
            $table->string('file_name')->nullable();
            $table->string('status')->default('requested');
            $table->string('requested_by')->nullable();
            $table->text('message')->nullable();
            $table->longText('output')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_restores');
    }
};
