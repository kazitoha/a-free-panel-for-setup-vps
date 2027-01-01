<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_permission_changes', function (Blueprint $table) {
            $table->id();
            $table->string('root');
            $table->string('path');
            $table->string('mode', 4)->nullable();
            $table->string('owner', 64)->nullable();
            $table->string('group', 64)->nullable();
            $table->boolean('recursive')->default(false);
            $table->string('requested_by')->nullable();
            $table->string('status', 20)->default('requested');
            $table->text('message')->nullable();
            $table->text('output')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_permission_changes');
    }
};
