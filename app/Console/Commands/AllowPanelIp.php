<?php

namespace App\Console\Commands;

use App\Rules\ValidIpOrCidr;
use App\Services\Security\PanelSecurity;
use Illuminate\Console\Command;
use InvalidArgumentException;

class AllowPanelIp extends Command
{
    protected $signature = 'panel:allow-ip
                            {ip? : IP address or CIDR range to allow}
                            {--remove : Remove the address from the allowlist}
                            {--clear : Remove every entry, which disables the IP restriction}
                            {--list : Print the current allowlist}';

    protected $description = 'Manage the panel IP allowlist used to recover from a lockout';

    public function handle(PanelSecurity $security): int
    {
        if ($this->option('clear')) {
            $security->clearAllowedIps();
            $this->info('The IP allowlist is empty. Every address can reach the panel again.');

            return self::SUCCESS;
        }

        $entries = $security->allowedIps();
        $ip = trim((string) $this->argument('ip'));

        if ($this->option('list') || $ip === '') {
            $this->printEntries($entries);

            return self::SUCCESS;
        }

        if (! ValidIpOrCidr::isValid($ip)) {
            $this->error('"'.$ip.'" is not an IP address or CIDR range.');

            return self::FAILURE;
        }

        if ($this->option('remove')) {
            $entries = array_values(array_filter($entries, fn (string $entry): bool => $entry !== $ip));

            try {
                $security->saveAllowedIps(implode("\n", $entries));
            } catch (InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->info('Removed '.$ip.'.');
            $this->printEntries($security->allowedIps());

            return self::SUCCESS;
        }

        $entries[] = $ip;

        try {
            $security->saveAllowedIps(implode("\n", $entries));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Allowed '.$ip.'.');
        $this->printEntries($security->allowedIps());

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $entries
     */
    private function printEntries(array $entries): void
    {
        if ($entries === []) {
            $this->line('IP restriction is off: every address can reach the panel.');
            $this->line('Run "php artisan panel:allow-ip <ip>" to restrict access.');

            return;
        }

        $this->line('Allowlisted addresses:');

        foreach ($entries as $entry) {
            $this->line('  · '.$entry);
        }
    }
}
