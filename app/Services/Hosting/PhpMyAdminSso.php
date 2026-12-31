<?php

namespace App\Services\Hosting;

use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;

class PhpMyAdminSso
{
    public const SESSION_NAME = 'panel_pma_signon';

    /**
     * @return array{username: string, password: string, host: string, port: int}|null
     */
    public function credentials(): ?array
    {
        $config = (array) config('database.connections.mysql_admin', []);
        $username = $config['username'] ?? null;
        $password = $config['password'] ?? null;

        if (! is_string($username) || trim($username) === '' || ! is_string($password) || $password === '') {
            return null;
        }

        return [
            'username' => trim($username),
            'password' => $password,
            'host' => (string) ($config['host'] ?? '127.0.0.1'),
            'port' => (int) ($config['port'] ?? 3306),
        ];
    }

    public function available(): bool
    {
        return $this->credentials() !== null;
    }

    public function phpMyAdminUrl(): string
    {
        $url = trim((string) config('panel.phpmyadmin_url', '/phpmyadmin/'));

        if ($url === '') {
            $url = '/phpmyadmin/';
        }

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return rtrim($url, '/').'/';
        }

        return rtrim(url('/'.ltrim($url, '/')), '/').'/';
    }

    public function signonUrl(): string
    {
        $configured = trim((string) config('panel.phpmyadmin_signon_url', ''));

        return $configured !== '' ? $configured : route('admin.phpmyadmin.signon');
    }

    public function logoutUrl(): string
    {
        $configured = trim((string) config('panel.phpmyadmin_logout_url', ''));

        return $configured !== '' ? $configured : route('admin.phpmyadmin.logout');
    }

    public function databasesUrl(): string
    {
        return route('filament.admin.pages.databases');
    }

    public function cookieSecure(): bool
    {
        return str_starts_with(strtolower($this->signonUrl()), 'https://');
    }

    /**
     * @return array{lifetime: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string}
     */
    public function cookieParams(): array
    {
        return [
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $this->cookieSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    public function sessionSavePath(): string
    {
        $configured = trim((string) config('panel.phpmyadmin_session_save_path', ''));

        if ($configured !== '') {
            return rtrim($configured, '/\\');
        }

        $path = trim((string) ini_get('session.save_path'));

        if ($path === '') {
            return rtrim(sys_get_temp_dir(), '/\\');
        }

        $segments = explode(';', $path);
        $candidate = trim((string) end($segments));

        if ($candidate === '') {
            return rtrim(sys_get_temp_dir(), '/\\');
        }

        return rtrim($candidate, '/\\');
    }

    /**
     * Create a PHP session file holding the MySQL admin credentials for
     * phpMyAdmin's signon authentication handler.
     *
     * @throws RuntimeException
     */
    public function createSession(): string
    {
        $credentials = $this->credentials();

        if ($credentials === null) {
            throw new RuntimeException('MySQL admin credentials are not configured.');
        }

        $sessionId = bin2hex(random_bytes(24));
        $directory = $this->sessionSavePath();

        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new RuntimeException('The PHP session directory is not writable.');
        }

        $data = [
            'PMA_single_signon_user' => $credentials['username'],
            'PMA_single_signon_password' => $credentials['password'],
            'PMA_single_signon_host' => $credentials['host'],
            'PMA_single_signon_port' => $credentials['port'],
            'PMA_single_signon_HMAC_secret' => bin2hex(random_bytes(16)),
        ];

        $temporaryPath = tempnam($directory, 'panel_pma_');

        if ($temporaryPath === false) {
            throw new RuntimeException('Could not create the phpMyAdmin session file.');
        }

        $targetPath = $directory.DIRECTORY_SEPARATOR.'sess_'.$sessionId;

        if (file_put_contents($temporaryPath, $this->encodeSession($data), LOCK_EX) === false
            || ! @chmod($temporaryPath, 0600)
            || ! @rename($temporaryPath, $targetPath)) {
            @unlink($temporaryPath);

            throw new RuntimeException('Could not write the phpMyAdmin session file.');
        }

        return $sessionId;
    }

    public function destroySession(?string $sessionId): void
    {
        $path = $this->sessionPath($sessionId);

        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    public function forgetCookie(): Cookie
    {
        $params = $this->cookieParams();

        return cookie(
            self::SESSION_NAME,
            null,
            -2628000,
            $params['path'],
            $params['domain'] !== '' ? $params['domain'] : null,
            $params['secure'],
            $params['httponly'],
            false,
            'lax',
        );
    }

    public function sessionHasError(?string $sessionId): bool
    {
        $path = $this->sessionPath($sessionId);

        if ($path === null || ! is_file($path)) {
            return false;
        }

        $contents = @file_get_contents($path);

        return is_string($contents) && str_contains($contents, 'PMA_single_signon_error_message');
    }

    private function sessionPath(?string $sessionId): ?string
    {
        if ($sessionId === null || preg_match('/^[A-Za-z0-9,-]{16,128}$/', $sessionId) !== 1) {
            return null;
        }

        return $this->sessionSavePath().DIRECTORY_SEPARATOR.'sess_'.$sessionId;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function encodeSession(array $data): string
    {
        if ((string) ini_get('session.serialize_handler') === 'php_serialize') {
            return serialize($data);
        }

        $encoded = '';

        foreach ($data as $key => $value) {
            $encoded .= $key.'|'.serialize($value);
        }

        return $encoded;
    }
}
