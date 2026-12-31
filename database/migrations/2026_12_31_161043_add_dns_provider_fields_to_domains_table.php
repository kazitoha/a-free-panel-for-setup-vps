<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->string('dns_provider', 20)->default('local')->after('dns_zone');
            $table->string('cloudflare_zone_id')->nullable()->after('dns_provider');
            $table->text('cloudflare_api_token')->nullable()->after('cloudflare_zone_id');
            $table->boolean('cloudflare_proxied')->default(false)->after('cloudflare_api_token');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn([
                'dns_provider',
                'cloudflare_zone_id',
                'cloudflare_api_token',
                'cloudflare_proxied',
            ]);
        });
    }
};
