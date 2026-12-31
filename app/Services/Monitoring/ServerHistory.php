<?php

namespace App\Services\Monitoring;

use App\Models\ServerStatHistory;
use Carbon\CarbonInterface;

/**
 * Time-series history of the CPU load, memory and disk snapshot recorded by
 * the server:check scheduler command. Used for dashboard sparklines.
 */
class ServerHistory
{
    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function record(array $snapshot, ?CarbonInterface $at = null): ServerStatHistory
    {
        $load = (array) ($snapshot['load'] ?? [0, 0, 0]);

        return ServerStatHistory::query()->create([
            'load_1' => (float) ($load[0] ?? 0),
            'load_5' => (float) ($load[1] ?? 0),
            'load_15' => (float) ($load[2] ?? 0),
            'memory_percent' => (float) data_get($snapshot, 'memory.percent', 0),
            'disk_percent' => (float) data_get($snapshot, 'disk.percent', 0),
            'captured_at' => $at ?? now(),
        ]);
    }

    /**
     * Bucket a metric into at most $points averages over the last $hours.
     *
     * @return list<float>
     */
    public function series(string $metric, int $hours = 24, int $points = 24): array
    {
        if (! in_array($metric, ['load_1', 'load_5', 'load_15', 'memory_percent', 'disk_percent'], true)) {
            return [];
        }

        $start = now()->subHours($hours);
        $spanSeconds = max(1, now()->getTimestamp() - $start->getTimestamp());

        $rows = ServerStatHistory::query()
            ->where('captured_at', '>=', $start)
            ->orderBy('captured_at')
            ->get(['captured_at', $metric]);

        if ($rows->isEmpty()) {
            return [];
        }

        $buckets = array_fill(0, $points, []);

        foreach ($rows as $row) {
            $offset = max(0, $row->captured_at->getTimestamp() - $start->getTimestamp());
            $index = min($points - 1, (int) floor($offset / $spanSeconds * $points));
            $buckets[$index][] = (float) $row->getAttribute($metric);
        }

        $series = [];

        foreach ($buckets as $values) {
            if ($values !== []) {
                $series[] = round(array_sum($values) / count($values), 1);
            }
        }

        return $series;
    }

    public function prune(int $days): int
    {
        return ServerStatHistory::query()
            ->where('captured_at', '<', now()->subDays(max(1, $days)))
            ->delete();
    }
}
