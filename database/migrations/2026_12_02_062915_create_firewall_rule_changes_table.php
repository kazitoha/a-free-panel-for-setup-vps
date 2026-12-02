<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('firewall_rule_changes', function (Blueprint $table) {
            $table->id();
            $table->string('operation');
            $table->unsignedSmallInteger('port')->nullable();
            $table->string('protocol')->nullable();
            $table->string('source', 64)->nullable();
            $table->char('rule_key', 64)->nullable();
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
        Schema::dropIfExists('firewall_rule_changes');
    }
};
