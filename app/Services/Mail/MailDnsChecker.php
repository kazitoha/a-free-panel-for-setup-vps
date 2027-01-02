<?php

namespace App\Services\Mail;

class MailDnsChecker
{
    /**
     * Compare the records Mailu reports with the records currently published
     * in the domain's DNS zone.
     *
     * @param  array{mx?: ?string, spf?: ?string, dkim?: ?string, dmarc?: ?string}  $expected
     * @param  list<array{name: string, type: string, ttl: int, content: string, disabled?: bool}>  $records
     * @return list<array{label: string, status: string, expected: string, actual: ?string}>
     */
    public function check(array $expected, array $records): array
    {
        $checks = [];

        $checks[] = $this->checkRecord(
            'MX',
            '@',
            'MX',
            (string) ($expected['mx'] ?? ''),
            $records,
        );

        $checks[] = $this->checkRecord(
            'SPF',
            '@',
            'TXT',
            (string) ($expected['spf'] ?? ''),
            $records,
        );

        [$dkimName, $dkimContent] = $this->parseDkim((string) ($expected['dkim'] ?? ''));
        $checks[] = $this->checkRecord('DKIM', $dkimName, 'TXT', $dkimContent, $records);

        $checks[] = $this->checkRecord(
            'DMARC',
            '_dmarc',
            'TXT',
            (string) ($expected['dmarc'] ?? ''),
            $records,
        );

        return $checks;
    }

    /**
     * @param  list<array{name: string, type: string, ttl: int, content: string, disabled?: bool}>  $records
     * @return array{label: string, status: string, expected: string, actual: ?string}
     */
    private function checkRecord(string $label, string $name, string $type, string $expected, array $records): array
    {
        if (trim($expected) === '') {
            return ['label' => $label, 'status' => 'not_set', 'expected' => '—', 'actual' => null];
        }

        $expected = trim($expected);
        $actual = null;
        $normalizedName = strtolower(trim($name, '.'));

        foreach ($records as $record) {
            if (strtoupper($record['type']) !== $type) {
                continue;
            }

            $recordName = strtolower(rtrim((string) $record['name'], '.'));

            if ($normalizedName !== '' && $normalizedName !== '@' && $recordName !== '' && $recordName !== $normalizedName) {
                if (! str_starts_with($recordName, $normalizedName.'.')) {
                    continue;
                }
            }

            $content = $this->normalize((string) $record['content']);

            if ($content === $this->normalize($expected)) {
                return ['label' => $label, 'status' => 'ok', 'expected' => $expected, 'actual' => (string) $record['content']];
            }

            $actual = (string) $record['content'];
        }

        return [
            'label' => $label,
            'status' => $actual === null ? 'missing' : 'mismatch',
            'expected' => $expected,
            'actual' => $actual,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function parseDkim(string $value): array
    {
        $value = trim($value);

        if ($value === '') {
            return ['_domainkey', ''];
        }

        if (preg_match('/^(\S+)\s+IN\s+TXT\s+"?(.+?)"?$/i', $value, $matches) === 1) {
            return [$matches[1], trim($matches[2])];
        }

        return ['mail._domainkey', $value];
    }

    private function normalize(string $value): string
    {
        $value = trim($value);

        if (strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
            $value = substr($value, 1, -1);
        }

        if (preg_match('/^\d{1,5}\s+(\S+)$/', $value, $matches) === 1) {
            $value = $matches[1];
        }

        return strtolower(rtrim($value, '.'));
    }
}
