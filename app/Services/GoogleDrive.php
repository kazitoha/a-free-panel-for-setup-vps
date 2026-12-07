<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleDrive
{
    private const REFRESH_TOKEN_SETTING = 'google_drive_refresh_token';

    private const CONNECTED_EMAIL_SETTING = 'google_drive_connected_email';

    private const DAILY_BACKUPS_SETTING = 'google_drive_daily_backups_enabled';

    private const SERVICE_ACCOUNT_SCOPE = 'https://www.googleapis.com/auth/drive';

    private const DRIVE_FILE_SCOPE = 'https://www.googleapis.com/auth/drive.file';

    public function hasOAuthCredentials(): bool
    {
        return filled(config('services.google_drive.client_id'))
            && filled(config('services.google_drive.client_secret'));
    }

    public function usesServiceAccount(): bool
    {
        return $this->serviceAccount() !== null;
    }

    public function isConfigured(): bool
    {
        if ($this->usesServiceAccount()) {
            return filled(config('services.google_drive.folder_id'));
        }

        return $this->hasOAuthCredentials();
    }

    public function isConnected(): bool
    {
        if ($this->usesServiceAccount()) {
            return $this->isConfigured();
        }

        return filled($this->setting(self::REFRESH_TOKEN_SETTING));
    }

    public function connectedEmail(): ?string
    {
        if ($this->usesServiceAccount()) {
            return $this->serviceAccount()['client_email'] ?? null;
        }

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
        if (! $this->hasOAuthCredentials()) {
            throw new RuntimeException('Google OAuth credentials are not configured.');
        }

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google_drive.client_id'),
            'redirect_uri' => route('google-drive.callback'),
            'response_type' => 'code',
            'scope' => 'openid email '.self::DRIVE_FILE_SCOPE,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $authorizationCode): void
    {
        if (! $this->hasOAuthCredentials()) {
            throw new RuntimeException('Google OAuth credentials are not configured.');
        }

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

        $this->guardGrantedScopes($tokens);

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
        $accessToken = $this->accessToken();

        $metadata = [
            'name' => $backup['filename'],
            'mimeType' => $backup['mime_type'],
        ];

        if ($this->usesServiceAccount()) {
            $folderId = config('services.google_drive.folder_id');

            if (! is_string($folderId) || $folderId === '') {
                throw new RuntimeException('Google Drive folder ID is not configured for the service account.');
            }

            $metadata['parents'] = [$folderId];
        }

        try {
            $upload = Http::withToken($accessToken)
                ->connectTimeout(10)
                ->timeout(30)
                ->withHeaders([
                    'X-Upload-Content-Type' => $backup['mime_type'],
                    'X-Upload-Content-Length' => (string) $backup['size_bytes'],
                ])
                ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&supportsAllDrives=true&fields=id,name,size', $metadata)
                ->throw();
        } catch (RequestException $exception) {
            if (! $this->usesServiceAccount() && $this->isInsufficientScope($exception)) {
                $this->forgetConnection();

                throw new GoogleDrivePermissionException(
                    'Google Drive permission is missing. Reconnect Google Drive and keep the Drive access checkbox checked.',
                    previous: $exception,
                );
            }

            throw $exception;
        }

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
            if (is_resource($file)) {
                fclose($file);
            }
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

    /**
     * @param  array<string, mixed>  $tokens
     */
    private function guardGrantedScopes(array $tokens): void
    {
        $scope = $tokens['scope'] ?? null;

        if (! is_string($scope) || trim($scope) === '') {
            return;
        }

        $grantedScopes = preg_split('/\s+/', trim($scope)) ?: [];

        if (! in_array(self::DRIVE_FILE_SCOPE, $grantedScopes, true)) {
            throw new GoogleDrivePermissionException(
                'Google did not grant Drive access. Reconnect Google Drive and keep the Drive access checkbox checked.'
            );
        }
    }

    private function isInsufficientScope(RequestException $exception): bool
    {
        $response = $exception->response;

        return $response->status() === 403
            && str_contains($response->body(), 'insufficient authentication scopes');
    }

    private function forgetConnection(): void
    {
        Setting::query()
            ->whereIn('key', [self::REFRESH_TOKEN_SETTING, self::CONNECTED_EMAIL_SETTING])
            ->delete();
    }

    private function accessToken(): string
    {
        if ($this->usesServiceAccount()) {
            return $this->serviceAccountAccessToken();
        }

        return $this->refreshAccessToken();
    }

    private function serviceAccountAccessToken(): string
    {
        $account = $this->serviceAccount();

        if ($account === null) {
            throw new RuntimeException('Google service account credentials are not configured.');
        }

        $issuedAt = time();

        $header = $this->base64UrlEncode(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
        ], JSON_THROW_ON_ERROR));

        $claims = $this->base64UrlEncode(json_encode([
            'iss' => $account['client_email'],
            'scope' => self::SERVICE_ACCOUNT_SCOPE,
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $issuedAt,
            'exp' => $issuedAt + 3600,
        ], JSON_THROW_ON_ERROR));

        $signature = '';

        if (! openssl_sign($header.'.'.$claims, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the Google service account assertion.');
        }

        $tokens = Http::asForm()
            ->connectTimeout(10)
            ->timeout(30)
            ->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $header.'.'.$claims.'.'.$this->base64UrlEncode($signature),
            ])
            ->throw()
            ->json();

        $accessToken = $tokens['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException('Google did not return an access token.');
        }

        return $accessToken;
    }

    /**
     * @return array{client_email:string, private_key:string}|null
     */
    private function serviceAccount(): ?array
    {
        $configured = config('services.google_drive.service_account_json');

        if (! is_string($configured) || trim($configured) === '') {
            return null;
        }

        $json = str_starts_with(trim($configured), '{')
            ? $configured
            : (is_file($configured) ? file_get_contents($configured) : false);

        if (! is_string($json)) {
            return null;
        }

        $decoded = json_decode($json, true);

        if (! is_array($decoded)
            || ! is_string($decoded['client_email'] ?? null)
            || ! is_string($decoded['private_key'] ?? null)) {
            return null;
        }

        return [
            'client_email' => $decoded['client_email'],
            'private_key' => $decoded['private_key'],
        ];
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function refreshAccessToken(): string
    {
        if (! $this->hasOAuthCredentials()) {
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

        $this->guardGrantedScopes($tokens);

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
