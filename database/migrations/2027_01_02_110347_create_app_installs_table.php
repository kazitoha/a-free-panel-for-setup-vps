<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_installs', function (Blueprint $table) {
            $table->id();
            $table->string('template');
            $table->string('domain');
            $table->string('document_root');
            $table->string('app_root')->nullable();
            $table->string('php_version')->nullable();
            $table->string('database_name')->nullable();
            $table->unsignedInteger('node_port')->nullable();
            $table->boolean('create_dns')->default(false);
            $table->string('status')->default('requested');
            $table->text('message')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_installs');
    }
};
