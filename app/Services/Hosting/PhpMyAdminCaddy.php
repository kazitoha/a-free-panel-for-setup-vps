<?php

namespace App\Services\Hosting;

class PhpMyAdminCaddy
{
    /**
     * Remove basic_auth blocks that protect phpMyAdmin from a Caddy file.
     * Returns null when no change is needed.
     */
    public function stripBasicAuth(string $fileName, string $contents): ?string
    {
        $wholeFile = basename($fileName) === 'phpmyadmin.caddy';
        $lineEnding = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split("/\r\n|\n|\r/", $contents);

        if ($lines === false) {
            return null;
        }

        $phpMyAdminLines = $wholeFile
            ? array_fill_keys(array_keys($lines), true)
            : $this->phpMyAdminLines($lines);

        $output = [];
        $skipDepth = 0;
        $changed = false;

        foreach ($lines as $index => $line) {
            if ($skipDepth > 0) {
                $skipDepth += $this->braceDelta($line);
                $changed = true;

                continue;
            }

            if (isset($phpMyAdminLines[$index]) && preg_match('/^\s*basic_auth(?:\s|$)/', $line) === 1) {
                $changed = true;
                $depth = $this->braceDelta($line);

                if ($depth > 0) {
                    $skipDepth = $depth;
                }

                continue;
            }

            $output[] = $line;
        }

        if (! $changed) {
            return null;
        }

        return implode($lineEnding, $output);
    }

    /**
     * Line indexes that belong to a phpMyAdmin site block (or its handle_path).
     *
     * @param  list<string>  $lines
     * @return array<int, true>
     */
    private function phpMyAdminLines(array $lines): array
    {
        $stack = [];
        $ranges = [];

        foreach ($lines as $index => $line) {
            foreach ($this->braceTokens($line) as $token) {
                if ($token === '{') {
                    $stack[] = $index;
                } elseif ($token === '}' && $stack !== []) {
                    $start = array_pop($stack);
                    $ranges[] = [$start, $index];
                }
            }
        }

        $marked = [];

        foreach ($ranges as [$start, $end]) {
            $isPhpMyAdmin = stripos($lines[$start], 'phpmyadmin') !== false;

            if (! $isPhpMyAdmin) {
                $relativeDepth = 0;

                for ($index = $start + 1; $index < $end; $index++) {
                    if ($relativeDepth === 0 && stripos($lines[$index], '/var/www/phpmyadmin') !== false) {
                        $isPhpMyAdmin = true;

                        break;
                    }

                    $relativeDepth += $this->braceDelta($lines[$index]);
                }
            }

            if (! $isPhpMyAdmin) {
                continue;
            }

            for ($index = $start; $index <= $end; $index++) {
                $marked[$index] = true;
            }
        }

        return $marked;
    }

    private function braceDelta(string $line): int
    {
        $delta = 0;

        foreach ($this->braceTokens($line) as $token) {
            $delta += $token === '{' ? 1 : -1;
        }

        return $delta;
    }

    /**
     * @return list<string>
     */
    private function braceTokens(string $line): array
    {
        $tokens = [];
        $quote = null;
        $escaped = false;
        $length = strlen($line);

        for ($index = 0; $index < $length; $index++) {
            $character = $line[$index];

            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;

                    continue;
                }

                if ($character === '\\') {
                    $escaped = true;

                    continue;
                }

                if ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === '"' || $character === "'") {
                $quote = $character;

                continue;
            }

            if ($character === '#') {
                break;
            }

            if ($character === '{' || $character === '}') {
                $tokens[] = $character;
            }
        }

        return $tokens;
    }
}
