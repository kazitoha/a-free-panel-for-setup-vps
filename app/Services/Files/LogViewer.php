<?php

namespace App\Services\Files;

use RuntimeException;

class LogViewer
{
    public const LEVELS = ['all', 'emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    /**
     * @return list<array{name: string, path: string, size: int, modified_at: string, readable: bool}>
     */
    public function files(): array
    {
        $files = [];

        foreach ($this->directories() as $directory) {
            $paths = glob($directory.'/*.log') ?: [];
            sort($paths);

            foreach ($paths as $path) {
                if (! is_file($path)) {
                    continue;
                }

                $modifiedAt = @filemtime($path);

                $files[] = [
                    'name' => basename($path),
                    'path' => $path,
                    'size' => (int) (@filesize($path) ?: 0),
                    'modified_at' => $modifiedAt === false ? '—' : date('Y-m-d H:i', $modifiedAt),
                    'readable' => is_readable($path),
                ];
            }
        }

        usort($files, fn (array $a, array $b): int => strcmp($b['modified_at'], $a['modified_at']));

        return $files;
    }

    /**
     * @return list<array{timestamp: string, level: string, message: string}>
     */
    public function entries(
        string $path,
        int $limit = 500,
        string $search = '',
        string $level = 'all',
        int $maxBytes = 4 * 1024 * 1024,
    ): array {
        $path = $this->validatePath($path);
        $limit = max(1, min($limit, 5000));
        $level = strtolower($level);

        if (! in_array($level, self::LEVELS, true)) {
            $level = 'all';
        }

        $contents = $this->tail($path, $maxBytes);

        if (trim($contents) === '') {
            return [];
        }

        $entries = [];
        $current = null;

        foreach (preg_split("/\r\n|\n|\r/", $contents) ?: [] as $line) {
            if (preg_match('/^\[(?<timestamp>[^\]]+)\]\s+(?<channel>[\w\-]+)\.(?<level>[A-Z]+):\s?(?<message>.*)$/', $line, $matches) === 1) {
                if ($current !== null) {
                    $entries[] = $current;
                }

                $current = [
                    'timestamp' => $matches['timestamp'],
                    'level' => strtolower($matches['level']),
                    'message' => $matches['message'],
                ];

                continue;
            }

            if ($current === null) {
                if (trim($line) === '') {
                    continue;
                }

                $current = ['timestamp' => '', 'level' => 'unknown', 'message' => ''];
            }

            $current['message'] .= ($current['message'] === '' ? '' : "\n").$line;
        }

        if ($current !== null) {
            $entries[] = $current;
        }

        if ($search !== '') {
            $entries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => stripos($entry['message'], $search) !== false
                    || stripos($entry['timestamp'], $search) !== false,
            ));
        }

        if ($level !== 'all') {
            $entries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => $entry['level'] === $level,
            ));
        }

        return array_slice($entries, -$limit);
    }

    public function clear(string $path): void
    {
        $path = $this->validatePath($path);

        if (! is_writable($path)) {
            throw new RuntimeException('The log file is not writable by the panel user.');
        }

        if (@file_put_contents($path, '') === false) {
            throw new RuntimeException('Could not clear the log file.');
        }
    }

    public function validatePath(string $path): string
    {
        $realPath = realpath($path);

        if ($realPath === false || ! is_file($realPath)) {
            throw new RuntimeException('That log file does not exist.');
        }

        foreach ($this->directories() as $directory) {
            $realDirectory = realpath($directory);

            if ($realDirectory !== false && ($realPath === $realDirectory || str_starts_with($realPath, rtrim($realDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR))) {
                return $realPath;
            }
        }

        throw new RuntimeException('That file is outside the log directories.');
    }

    /**
     * @return list<string>
     */
    public function directories(): array
    {
        $configured = config('panel.log_viewer_paths', []);

        if (! is_array($configured) || $configured === []) {
            $configured = [storage_path('logs')];
        }

        $directories = [];

        foreach ($configured as $directory) {
            if (! is_string($directory) || trim($directory) === '' || ! is_dir($directory)) {
                continue;
            }

            $directories[$directory] = $directory;
        }

        return array_values($directories);
    }

    private function tail(string $path, int $maxBytes): string
    {
        $size = (int) (@filesize($path) ?: 0);

        if ($size === 0) {
            return '';
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Could not read the log file.');
        }

        try {
            if ($size > $maxBytes) {
                fseek($handle, -$maxBytes, SEEK_END);
                $contents = (string) stream_get_contents($handle);
                $firstBreak = strpos($contents, "\n");
                $contents = $firstBreak === false ? $contents : substr($contents, $firstBreak + 1);

                return $contents;
            }

            return (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
    }
}
