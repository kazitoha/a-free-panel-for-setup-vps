<?php

namespace App\Console\Commands;

use App\Services\Files\TerminalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class TerminalWorker extends Command
{
    protected $signature = 'terminal:work {--once : Process at most one pending command and exit}';

    protected $description = 'Run commands queued from the File manager terminal as www-data';

    public function handle(TerminalService $terminal): int
    {
        if ($this->option('once')) {
            $terminal->runOnce();

            return self::SUCCESS;
        }

        $this->info('Terminal worker listening for commands.');

        $lastPrunedAt = 0;

        while (true) {
            try {
                $worked = $terminal->runOnce();

                if (time() - $lastPrunedAt > 300) {
                    $terminal->pruneOld();
                    $lastPrunedAt = time();
                }
            } catch (Throwable $exception) {
                Log::warning('Terminal worker loop failed: '.$exception->getMessage());
                $worked = false;
                usleep(500000);

                continue;
            }

            if (! $worked) {
                usleep(200000);
            }
        }
    }
}
