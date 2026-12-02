<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_updates', function (Blueprint $table) {
            $table->id();
            $table->string('package');
            $table->string('requested_by');
            $table->string('status');
            $table->integer('exit_code')->nullable();
            $table->text('output')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_updates');
    }
};
