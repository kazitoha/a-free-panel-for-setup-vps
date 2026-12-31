<?php

namespace App\Services\Monitoring;

use App\Models\Site;
use App\Models\SiteCheck;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class UptimeHistory
{
    public function __construct(private int $buckets = 48) {}

    /**
     * @return array{
     *     uptime_24h: float|null,
     *     uptime_7d: float|null,
     *     avg_response_24h: int|null,
     *     checks_24h: int,
     *     failures_24h: int,
     *     transitions_24h: int,
     *     last_failure: CarbonInterface|null
     * }
     */
    public function summary(Site $site): array
    {
        $since = now()->subDay();

        $window = $site->checks()
            ->where('checked_at', '>=', $since)
            ->orderBy('checked_at')
            ->get(['is_up', 'response_ms', 'checked_at']);

        $failures = $window->where('is_up', false)->count();

        $transitions = 0;
        $previous = null;

        foreach ($window as $check) {
            if ($previous !== null && $previous !== $check->is_up) {
                $transitions++;
            }

            $previous = $check->is_up;
        }

        return [
            'uptime_24h' => $site->uptimePercent(24),
            'uptime_7d' => $site->uptimePercent(24 * 7),
            'avg_response_24h' => $window->isEmpty() ? null : (int) round((float) $window->avg('response_ms')),
            'checks_24h' => $window->count(),
            'failures_24h' => $failures,
            'transitions_24h' => $transitions,
            'last_failure' => $site->checks()
                ->where('is_up', false)
                ->latest('checked_at')
                ->value('checked_at'),
        ];
    }

    /**
     * Build a small inline SVG: one bar per 30-minute bucket (green when every
     * check in the bucket passed, red otherwise) plus a response-time line.
     */
    public function sparkline(Site $site, int $hours = 24): string
    {
        $window = $site->checks()
            ->where('checked_at', '>=', now()->subHours($hours))
            ->orderBy('checked_at')
            ->get(['is_up', 'response_ms', 'checked_at']);

        $width = 640;
        $height = 72;
        $barWidth = $width / $this->buckets;

        $buckets = $this->bucket($window, $hours);

        $bars = '';
        $points = [];
        $maxResponse = max(1, (int) $window->max('response_ms'));

        foreach ($buckets as $index => $bucket) {
            $x = (int) round($index * $barWidth);

            if ($bucket['total'] === 0) {
                $bars .= sprintf('<rect x="%d" y="%d" width="%d" height="%d" fill="#e5e7eb"/>', $x, $height - 8, max(1, (int) ceil($barWidth) - 1), 8);

                continue;
            }

            $color = $bucket['up'] === $bucket['total'] ? '#10b981' : ($bucket['up'] === 0 ? '#ef4444' : '#f59e0b');

            $bars .= sprintf(
                '<rect x="%d" y="%d" width="%d" height="%d" fill="%s"/>',
                $x,
                $height - 8,
                max(1, (int) ceil($barWidth) - 1),
                8,
                $color,
            );

            if ($bucket['avg_ms'] !== null) {
                $y = $height - 12 - (int) round($bucket['avg_ms'] / $maxResponse * 52);
                $points[] = sprintf('%d,%d', $x + (int) round($barWidth / 2), max(2, $y));
            }
        }

        $line = $points !== []
            ? '<polyline fill="none" stroke="#0ea5e9" stroke-width="1.5" points="'.implode(' ', $points).'"/>'
            : '';

        return '<svg viewBox="0 0 '.$width.' '.$height.'" width="100%" height="72" role="img" aria-label="Uptime and response time for '.e($site->name).'">'
            .'<line x1="0" y1="'.($height - 8).'" x2="'.$width.'" y2="'.($height - 8).'" stroke="#d1d5db" stroke-width="1"/>'
            .$bars
            .$line
            .'</svg>'
            .'<p style="font-size:11px;color:#6b7280;margin:4px 0 0">Green bars: all checks passed · amber: mixed · red: down · blue line: response time</p>';
    }

    /**
     * Average response time across all sites, bucketed over a recent window.
     *
     * @return list<float>
     */
    public function responseSeries(int $hours = 24, int $points = 24): array
    {
        $start = now()->subHours($hours);
        $spanSeconds = max(1, now()->getTimestamp() - $start->getTimestamp());

        $checks = SiteCheck::query()
            ->where('checked_at', '>=', $start)
            ->whereNotNull('response_ms')
            ->orderBy('checked_at')
            ->get(['response_ms', 'checked_at']);

        if ($checks->isEmpty()) {
            return [];
        }

        $buckets = array_fill(0, $points, []);

        foreach ($checks as $check) {
            $offset = max(0, $check->checked_at->getTimestamp() - $start->getTimestamp());
            $index = min($points - 1, (int) floor($offset / $spanSeconds * $points));
            $buckets[$index][] = (int) $check->response_ms;
        }

        $series = [];

        foreach ($buckets as $values) {
            if ($values !== []) {
                $series[] = round(array_sum($values) / count($values), 1);
            }
        }

        return $series;
    }

    /**
     * @param  Collection<int, SiteCheck>  $checks
     * @return list<array{total: int, up: int, avg_ms: int|null}>
     */
    private function bucket($checks, int $hours): array
    {
        $buckets = array_fill(0, $this->buckets, ['total' => 0, 'up' => 0, 'sum_ms' => 0, 'avg_ms' => null]);
        $start = now()->subHours($hours)->getTimestamp();
        $spanSeconds = max(1, now()->getTimestamp() - $start);

        foreach ($checks as $check) {
            $offset = $check->checked_at->getTimestamp() - $start;
            $index = min($this->buckets - 1, max(0, (int) floor($offset / $spanSeconds * $this->buckets)));

            $buckets[$index]['total']++;
            $buckets[$index]['up'] += $check->is_up ? 1 : 0;
            $buckets[$index]['sum_ms'] += $check->response_ms;
        }

        return array_map(function (array $bucket): array {
            $bucket['avg_ms'] = $bucket['total'] > 0
                ? (int) round($bucket['sum_ms'] / $bucket['total'])
                : null;

            unset($bucket['sum_ms']);

            return $bucket;
        }, $buckets);
    }
}
