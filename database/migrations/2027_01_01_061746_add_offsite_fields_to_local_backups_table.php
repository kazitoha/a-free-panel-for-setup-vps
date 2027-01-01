<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_backups', function (Blueprint $table) {
            $table->string('offsite_status')->nullable()->after('message');
            $table->string('offsite_key')->nullable()->after('offsite_status');
            $table->timestamp('offsite_uploaded_at')->nullable()->after('offsite_key');
            $table->text('offsite_error')->nullable()->after('offsite_uploaded_at');
            $table->boolean('encrypted')->default(false)->after('offsite_error');
            $table->string('verify_status')->nullable()->after('encrypted');
            $table->text('verify_message')->nullable()->after('verify_status');
            $table->timestamp('verified_at')->nullable()->after('verify_message');
        });
    }

    public function down(): void
    {
        Schema::table('local_backups', function (Blueprint $table) {
            $table->dropColumn([
                'offsite_status',
                'offsite_key',
                'offsite_uploaded_at',
                'offsite_error',
                'encrypted',
                'verify_status',
                'verify_message',
                'verified_at',
            ]);
        });
    }
};
