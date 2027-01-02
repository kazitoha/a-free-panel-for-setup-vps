<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_backups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->string('requested_by')->nullable();
            $table->string('status')->default('requested');
            $table->string('file_name')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->boolean('includes_files')->default(true);
            $table->boolean('includes_database')->default(false);
            $table->text('message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('restore_requested_at')->nullable();
            $table->string('restore_requested_by')->nullable();
            $table->string('restore_status')->nullable();
            $table->text('restore_message')->nullable();
            $table->timestamp('restore_completed_at')->nullable();
            $table->timestamps();

            $table->index(['domain_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_backups');
    }
};
