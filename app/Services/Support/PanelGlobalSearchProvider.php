<?php

namespace App\Services\Support;

use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Topbar global search: matches navigation options (pages and resources) by
 * name, group, URL slug and common keywords, then appends the default
 * Filament record search results.
 */
class PanelGlobalSearchProvider implements GlobalSearchProvider
{
    /**
     * Extra search terms per navigation label (lowercase label => keywords).
     *
     * @var array<string, list<string>>
     */
    private const KEYWORDS = [
        'dashboard' => ['home', 'overview', 'status', 'start'],
        'sites' => ['site monitoring', 'uptime', 'http check', 'tcp check', 'ssl', 'keyword', 'response time'],
        'domains' => ['domain', 'vhost', 'caddy sites', 'dns records', 'ssl certificate', 'proxy'],
        'mail' => ['mailu', 'mailbox', 'email', 'alias', 'smtp', 'imap', 'dkim', 'spf', 'dmarc', 'mail queue'],
        'health' => ['server health', 'cpu', 'ram', 'memory', 'disk', 'services', 'monitoring', 'stats'],
        'incidents' => ['alerts', 'outage', 'downtime', 'ssl warning', 'incident history'],
        'logs' => ['log viewer', 'laravel log', 'error log', 'application log'],
        'databases' => ['mysql', 'database', 'db', 'db users', 'privileges', 'export', 'backup database'],
        'file manager' => ['files', 'file', 'upload', 'editor', 'browse', 'folders'],
        'services' => ['systemd', 'restart service', 'reload service', 'caddy', 'php-fpm', 'mysql'],
        'web server config' => ['caddy', 'caddyfile', 'config', 'vhost', 'nginx', 'web server'],
        'firewall' => ['ports', 'ufw', 'network', 'allowlist', 'open ports'],
        'connect' => ['connect', 'pair', 'pairing', 'join', 'sync', 'master', 'slave', 'second server', 'server sync'],
        'system schedules' => ['cron', 'crontab', 'systemd timers', 'timers', 'system schedule'],
        'cache' => ['clear cache', 'optimize', 'config cache', 'view cache'],
        'backups' => ['backup', 'restore', 'google drive', 'local backup', 'snapshot'],
        'package updates' => ['updates', 'apt', 'upgrade', 'packages', 'phpmyadmin update', 'github', 'panel update', 'self update'],
        'scheduler' => ['cron', 'scheduled tasks', 'tasks', 'task scheduler'],
        'php versions' => ['php', 'php-fpm', 'versions', 'install php', 'extensions'],
        'access & throttling' => ['security', 'ip allowlist', 'login lockout', 'throttle', 'throttling'],
        'panel users' => ['users', 'panel users', 'roles', 'operators', 'admins'],
        'activity log' => ['audit', 'activity', 'history', 'audit log'],
        'alert settings' => ['settings', 'alerts', 'telegram', 'slack', 'discord', 'webhook', 'email alerts', 'quiet hours', 'maintenance window', 'thresholds'],
    ];

    public function getResults(string $query): ?GlobalSearchResults
    {
        $query = trim($query);

        if ($query === '') {
            return null;
        }

        $results = GlobalSearchResults::make();

        $navigation = $this->navigationResults($query);

        if ($navigation !== []) {
            $results->category('Pages & tools', $navigation);
        }

        $default = (new DefaultGlobalSearchProvider)->getResults($query);

        if ($default !== null) {
            foreach ($default->getCategories() as $category => $items) {
                $results->category((string) $category, $items);
            }
        }

        return $results;
    }

    /**
     * @return list<GlobalSearchResult>
     */
    private function navigationResults(string $query): array
    {
        $needle = mb_strtolower($query);
        $matches = [];

        $home = Filament::getHomeUrl();

        if (filled($home)) {
            $this->consider($matches, 'Dashboard', 'General', $home, $needle);
        }

        foreach (Filament::getNavigation() as $group) {
            if (! $group instanceof NavigationGroup) {
                continue;
            }

            $groupLabel = $this->text($group->getLabel());
            $items = $group->getItems();

            foreach ($items as $item) {
                if (! $item instanceof NavigationItem || ! $item->isVisible()) {
                    continue;
                }

                $url = $item->getUrl();

                if (blank($url)) {
                    continue;
                }

                $this->consider($matches, $this->text($item->getLabel()), $groupLabel, $url, $needle);
            }
        }

        usort($matches, fn (array $a, array $b): int => [$a['score'], $a['label']] <=> [$b['score'], $b['label']]);

        return array_map(
            fn (array $match): GlobalSearchResult => new GlobalSearchResult(
                title: $match['label'],
                url: $match['url'],
                details: ['Group' => $match['group'] !== '' ? $match['group'] : 'General'],
            ),
            $matches,
        );
    }

    /**
     * @param  list<array{label: string, group: string, url: string, score: int}>  $matches
     */
    private function consider(array &$matches, string $label, string $group, string $url, string $needle): void
    {
        $labelLower = mb_strtolower($label);
        $groupLower = mb_strtolower($group);
        $urlLower = mb_strtolower((string) parse_url($url, PHP_URL_PATH));
        $keywords = self::KEYWORDS[$labelLower] ?? [];

        $score = null;

        if ($labelLower === $needle) {
            $score = 0;
        } elseif (str_starts_with($labelLower, $needle)) {
            $score = 1;
        } elseif (str_contains($labelLower, $needle)) {
            $score = 2;
        } elseif (str_contains($groupLower, $needle) || str_contains($urlLower, $needle)) {
            $score = 3;
        } else {
            foreach ($keywords as $keyword) {
                if (str_contains(mb_strtolower($keyword), $needle)) {
                    $score = 4;
                    break;
                }
            }
        }

        if ($score === null) {
            return;
        }

        $matches[] = [
            'label' => $label,
            'group' => $group,
            'url' => $url,
            'score' => $score,
        ];
    }

    private function text(string|Htmlable|null $value): string
    {
        if ($value instanceof Htmlable) {
            return trim(strip_tags($value->toHtml()));
        }

        return trim((string) $value);
    }
}
