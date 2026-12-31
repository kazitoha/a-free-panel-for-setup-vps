<?php

namespace App\Console\Commands;

use App\Services\Operations\PackageUpdates;
use Illuminate\Console\Command;

class CheckPackageUpdates extends Command
{
    protected $signature = 'updates:check';

    protected $description = 'Refresh the apt index, list upgradable packages and cache them for the panel (CLI only)';

    public function handle(PackageUpdates $updates): int
    {
        $packages = $updates->checkIndex();

        $updates->checkPhpAvailability();

        $checked = $updates->lastCheckedAt()?->format('H:i') ?? '-';

        if ($packages === []) {
            $this->line("{$checked} — all packages up to date");

            return self::SUCCESS;
        }

        foreach ($packages as $package) {
            $this->line(sprintf(
                '%s  %s → %s  (%s)',
                $package['name'],
                $package['current'],
                $package['new'],
                $package['source'],
            ));
        }

        return self::SUCCESS;
    }
}
