<?php

namespace App\Console\Commands;

use App\Services\Operations\ServiceAgent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RefreshMailQueue extends Command
{
    public const CACHE_KEY = 'mail.queue';

    protected $signature = 'mail:queue';

    protected $description = 'Refresh the cached Mailu postfix queue snapshot via the restricted helper';

    public function handle(ServiceAgent $agent): int
    {
        if (! $agent->available()) {
            Cache::put(self::CACHE_KEY, [
                'available' => false,
                'output' => '',
                'error' => 'The panel-service helper is not installed.',
                'at' => now()->toIso8601String(),
            ], now()->addHour());

            return self::SUCCESS;
        }

        try {
            $result = $agent->mailQueue();

            Cache::put(self::CACHE_KEY, [
                'available' => true,
                'output' => trim((string) ($result['output'] ?? '')),
                'error' => null,
                'at' => now()->toIso8601String(),
            ], now()->addMinutes(10));
        } catch (Throwable $exception) {
            Cache::put(self::CACHE_KEY, [
                'available' => true,
                'output' => '',
                'error' => $exception->getMessage(),
                'at' => now()->toIso8601String(),
            ], now()->addMinutes(10));
        }

        return self::SUCCESS;
    }
}
