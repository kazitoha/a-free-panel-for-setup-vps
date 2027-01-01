<?php

namespace App\Services\Backups;

use RuntimeException;

/**
 * Streaming XChaCha20-Poly1305 encryption for offsite backup copies.
 *
 * File layout:
 *   "VPBENC1"                     7 bytes magic
 *   header                        24 bytes secretstream header
 *   repeated:
 *     uint32be ciphertext length  4 bytes
 *     ciphertext                  length bytes
 *
 * Every chunk is authenticated; the final chunk is tagged TAG_FINAL so a
 * truncated upload fails to decrypt instead of silently losing data.
 */
class BackupEncryptor
{
    private const MAGIC = 'VPBENC1';

    private const CHUNK_SIZE = 65536;

    private const HEADER_SIZE = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;

    private const ABYTES = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    public function key(): string
    {
        $configured = trim((string) config('panel.backup_encryption_key', ''));

        if ($configured !== '') {
            $decoded = base64_decode($configured, true);

            if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
                throw new RuntimeException('PANEL_BACKUP_ENCRYPTION_KEY must be a base64-encoded 32-byte key.');
            }

            return $decoded;
        }

        $appKey = (string) config('app.key', '');

        if ($appKey === '') {
            throw new RuntimeException('APP_KEY is not configured, so backup encryption cannot derive a key.');
        }

        return hash('sha256', 'vps-panel-offsite-backup:'.$appKey, true);
    }

    public function encryptFile(string $source, string $destination): void
    {
        if (! is_file($source) || ! is_readable($source)) {
            throw new RuntimeException('The backup file to encrypt does not exist.');
        }

        $key = $this->key();
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);

        $input = fopen($source, 'rb');
        $output = fopen($destination, 'wb');

        if ($input === false || $output === false) {
            throw new RuntimeException('Could not open files for backup encryption.');
        }

        try {
            fwrite($output, self::MAGIC.$header);

            $pending = fread($input, self::CHUNK_SIZE);
            $pending = $pending === false ? '' : $pending;

            while (true) {
                $next = fread($input, self::CHUNK_SIZE);
                $next = $next === false ? '' : $next;
                $isFinal = $next === '';

                if ($pending === '' && ! $isFinal) {
                    break;
                }

                $tag = $isFinal
                    ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                    : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;

                $ciphertext = sodium_crypto_secretstream_xchacha20poly1305_push($state, $pending, '', $tag);

                fwrite($output, pack('N', strlen($ciphertext)).$ciphertext);

                if ($isFinal) {
                    break;
                }

                $pending = $next;
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    public function decryptFile(string $source, string $destination): void
    {
        $key = $this->key();
        $input = fopen($source, 'rb');
        $output = fopen($destination, 'wb');

        if ($input === false || $output === false) {
            throw new RuntimeException('Could not open the encrypted backup.');
        }

        try {
            $magic = fread($input, strlen(self::MAGIC));

            if ($magic !== self::MAGIC) {
                throw new RuntimeException('This file is not an encrypted VPS Panel backup.');
            }

            $header = fread($input, self::HEADER_SIZE);

            if ($header === false || strlen($header) !== self::HEADER_SIZE) {
                throw new RuntimeException('The encrypted backup header is truncated.');
            }

            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            $sawFinal = false;

            while (! feof($input)) {
                $lengthBytes = fread($input, 4);

                if ($lengthBytes === '' || $lengthBytes === false) {
                    break;
                }

                if (strlen($lengthBytes) !== 4) {
                    throw new RuntimeException('The encrypted backup is truncated.');
                }

                $length = unpack('N', $lengthBytes)[1];

                if ($length < self::ABYTES || $length > self::CHUNK_SIZE + self::ABYTES) {
                    throw new RuntimeException('The encrypted backup is corrupt (invalid chunk size).');
                }

                $ciphertext = $this->readExact($input, $length);
                $plaintext = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $ciphertext);

                if ($plaintext === false) {
                    throw new RuntimeException('Backup decryption failed: wrong key or corrupt data.');
                }

                [$chunk, $tag] = $plaintext;
                fwrite($output, $chunk);

                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    $sawFinal = true;
                    break;
                }
            }

            if (! $sawFinal) {
                throw new RuntimeException('The encrypted backup is incomplete (missing final chunk).');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /**
     * @param  resource  $handle
     */
    private function readExact($handle, int $length): string
    {
        $buffer = '';

        while (strlen($buffer) < $length && ! feof($handle)) {
            $chunk = fread($handle, $length - strlen($buffer));

            if ($chunk === false || $chunk === '') {
                break;
            }

            $buffer .= $chunk;
        }

        if (strlen($buffer) !== $length) {
            throw new RuntimeException('The encrypted backup is truncated.');
        }

        return $buffer;
    }
}
