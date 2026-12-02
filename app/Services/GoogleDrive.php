<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleDrive
{
    private const REFRESH_TOKEN_SETTING = 'google_drive_refresh_token';

    private const CONNECTED_EMAIL_SETTING = 'google_drive_connected_email';

    private const DAILY_BACKUPS_SETTING = 'google_drive_daily_backups_enabled';

    public function isConfigured(): bool
    {
        return filled(config('services.google_drive.client_id'))
            && filled(config('services.google_drive.client_secret'));
    }

    public function isConnected(): bool
    {
        return filled($this->setting(self::REFRESH_TOKEN_SETTING));
    }

    public function connectedEmail(): ?string
    {
        return $this->setting(self::CONNECTED_EMAIL_SETTING);
    }

    public function scheduledBackupsEnabled(): bool
    {
        return $this->setting(self::DAILY_BACKUPS_SETTING) === '1';
    }

    public function setScheduledBackupsEnabled(bool $enabled): void
    {
        $this->putSetting(self::DAILY_BACKUPS_SETTING, $enabled ? '1' : '0');
    }

    public function authorizationUrl(string $state): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Google OAuth credentials are not configured.');
        }

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google_drive.client_id'),
            'redirect_uri' => route('google-drive.callback'),
            'response_type' => 'code',
            'scope' => 'openid email https://www.googleapis.com/auth/drive.file',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $authorizationCode): void
    {
        $tokens = Http::asForm()
            ->connectTimeout(10)
            ->timeout(30)
            ->post('https://oauth2.googleapis.com/token', [
                'code' => $authorizationCode,
                'client_id' => config('services.google_drive.client_id'),
                'client_secret' => config('services.google_drive.client_secret'),
                'redirect_uri' => route('google-drive.callback'),
                'grant_type' => 'authorization_code',
            ])
            ->throw()
            ->json();

        $accessToken = $tokens['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException('Google did not return an access token.');
        }

        $user = Http::withToken($accessToken)
            ->connectTimeout(10)
            ->timeout(30)
            ->get('https://www.googleapis.com/oauth2/v2/userinfo')
            ->throw()
            ->json();

        $refreshToken = $tokens['refresh_token'] ?? $this->setting(self::REFRESH_TOKEN_SETTING);

        if (! is_string($refreshToken) || $refreshToken === '') {
            throw new RuntimeException('Google did not return a refresh token. Reconnect and approve offline access.');
        }

        $this->putSetting(self::REFRESH_TOKEN_SETTING, $refreshToken);
        $this->putSetting(self::CONNECTED_EMAIL_SETTING, (string) ($user['email'] ?? ''));
    }

    /**
     * @param  array{path:string, filename:string, mime_type:string, size_bytes:int}  $backup
     * @return array{id:string, name:string, size_bytes:int}
     */
    public function uploadBackup(array $backup): array
    {
        $accessToken = $this->refreshAccessToken();
        $upload = Http::withToken($accessToken)
            ->connectTimeout(10)
            ->timeout(30)
            ->withHeaders([
                'X-Upload-Content-Type' => $backup['mime_type'],
                'X-Upload-Content-Length' => (string) $backup['size_bytes'],
            ])
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id,name,size', [
                'name' => $backup['filename'],
                'mimeType' => $backup['mime_type'],
            ])
            ->throw();

        $uploadUrl = $upload->header('Location');
        $uploadHost = is_string($uploadUrl) ? parse_url($uploadUrl, PHP_URL_HOST) : null;
        $uploadScheme = is_string($uploadUrl) ? parse_url($uploadUrl, PHP_URL_SCHEME) : null;

        if ($uploadHost !== 'www.googleapis.com' || $uploadScheme !== 'https') {
            throw new RuntimeException('Google Drive did not return a valid upload URL.');
        }

        $file = fopen($backup['path'], 'rb');

        if ($file === false) {
            throw new RuntimeException('Could not read the temporary database backup.');
        }

        try {
            $result = Http::withToken($accessToken)
                ->connectTimeout(10)
                ->timeout(1800)
                ->withBody($file, $backup['mime_type'])
                ->withHeaders(['Content-Length' => (string) $backup['size_bytes']])
                ->put($uploadUrl)
                ->throw()
                ->json();
        } finally {
            fclose($file);
        }

        $fileId = $result['id'] ?? null;

        if (! is_string($fileId) || $fileId === '') {
            throw new RuntimeException('Google Drive did not confirm the uploaded backup.');
        }

        return [
            'id' => $fileId,
            'name' => (string) ($result['name'] ?? $backup['filename']),
            'size_bytes' => (int) ($result['size'] ?? $backup['size_bytes']),
        ];
    }

    private function refreshAccessToken(): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Google OAuth credentials are not configured.');
        }

        $refreshToken = $this->setting(self::REFRESH_TOKEN_SETTING);

        if (! is_string($refreshToken) || $refreshToken === '') {
            throw new RuntimeException('Google Drive is not connected.');
        }

        $tokens = Http::asForm()
            ->connectTimeout(10)
            ->timeout(30)
            ->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('services.google_drive.client_id'),
                'client_secret' => config('services.google_drive.client_secret'),
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ])
            ->throw()
            ->json();

        $accessToken = $tokens['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException('Google did not return an access token.');
        }

        return $accessToken;
    }

    private function setting(string $key): ?string
    {
        $value = Setting::query()->where('key', $key)->first()?->value;

        return is_string($value) ? $value : null;
    }

    private function putSetting(string $key, string $value): void
    {
        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );
    }
}
