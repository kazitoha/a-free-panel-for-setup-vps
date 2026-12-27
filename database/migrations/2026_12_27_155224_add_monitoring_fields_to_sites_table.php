<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('check_type')->default('http')->after('url');
            $table->unsignedSmallInteger('port')->nullable()->after('check_type');
            $table->string('method')->default('GET')->after('port');
            $table->unsignedSmallInteger('expected_status')->nullable()->after('method');
            $table->string('keyword')->nullable()->after('expected_status');
            $table->boolean('keyword_absent')->default(false)->after('keyword');
            $table->json('request_headers')->nullable()->after('keyword_absent');
            $table->text('request_body')->nullable()->after('request_headers');
            $table->unsignedInteger('response_threshold_ms')->nullable()->after('request_body');
            $table->boolean('last_check_ok')->nullable()->after('last_status_code');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn([
                'check_type',
                'port',
                'method',
                'expected_status',
                'keyword',
                'keyword_absent',
                'request_headers',
                'request_body',
                'response_threshold_ms',
                'last_check_ok',
            ]);
        });
    }
};
