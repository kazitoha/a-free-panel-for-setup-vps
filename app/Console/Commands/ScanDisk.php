<?php

namespace App\Console\Commands;

use App\Services\Monitoring\DiskUsage;
use Illuminate\Console\Command;

class ScanDisk extends Command
{
    protected $signature = 'disk:scan {--force : Scan even when the cached snapshot is still fresh}';

    protected $description = 'Scan disk usage, largest directories and files, then cache the result';

    public function handle(DiskUsage $disk): int
    {
        if (! $this->option('force') && ! $disk->needsScan()) {
            $this->line('disk snapshot is fresh — skipping');

            return self::SUCCESS;
        }

        $snapshot = $disk->scan();

        $this->line(sprintf(
            'disk %s / %s (%.1f%%) · scanned %d directories',
            DiskUsage::humanBytes($snapshot['disk']['used']),
            DiskUsage::humanBytes($snapshot['disk']['total']),
            $snapshot['disk']['percent'],
            count($snapshot['roots']),
        ));

        return self::SUCCESS;
    }
}
