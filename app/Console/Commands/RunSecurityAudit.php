<?php

namespace App\Console\Commands;

use App\Services\Security\SecurityAudit;
use App\Services\Support\ActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RunSecurityAudit extends Command
{
    protected $signature = 'security:audit';

    protected $description = 'Refresh host security probes (fail2ban, PHP-FPM disable_functions) and compute the security health score';

    public function handle(SecurityAudit $audit, ActivityLogger $activity): int
    {
        $report = $audit->refreshReport();
        $snapshot = Cache::get(SecurityAudit::SYSTEM_CACHE_KEY);
        $snapshot = is_array($snapshot) ? $snapshot : [];

        $this->line('Security score: '.$report['score'].'/100 ('.$report['grade'].') — '.$report['summary']);
        $this->line('fail2ban: '.(($snapshot['fail2ban_active'] ?? false) ? 'active' : 'inactive'));
        $this->line('PHP-FPM disabled functions: '.(implode(', ', (array) ($snapshot['php_disabled_functions'] ?? [])) ?: 'none'));

        $fingerprint = $report['score'].'|'.$report['grade'].'|'.implode(',', array_map(
            fn (array $check): string => $check['key'].':'.$check['status'],
            array_filter($report['checks'], fn (array $check): bool => $check['status'] !== 'pass'),
        ));
        $lastFingerprint = Cache::get('security.audit.last-log');

        if ($lastFingerprint !== $fingerprint) {
            $activity->log(
                'security.audit',
                'Security audit scored '.$report['score'].'/100',
                [
                    'score' => $report['score'],
                    'grade' => $report['grade'],
                    'fail2ban' => (bool) ($snapshot['fail2ban_active'] ?? false),
                    'php_disabled' => $snapshot['php_disabled_functions'] ?? [],
                ],
            );

            Cache::put('security.audit.last-log', $fingerprint, now()->addYear());
        }

        return self::SUCCESS;
    }
}
