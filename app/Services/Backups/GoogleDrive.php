<?php

namespace App\Services\Backups;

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

    private const BACKUP_ROOT_FOLDER = 'vps_database_backup';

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
     * @param  array{path:string, filename:string, mime_type:string, size_bytes:int, database:string}  $backup
     * @return array{id:string, name:string, size_bytes:int}
     */
    public function uploadBackup(array $backup): array
    {
        $accessToken = $this->accessToken();

        $metadata = [
            'name' => $backup['filename'],
            'mimeType' => $backup['mime_type'],
            'parents' => [$this->ensureBackupFolder($backup['database'], $accessToken)],
        ];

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
     * Delete backup files older than the retention window inside the backup tree.
     */
    public function pruneBackups(int $days): int
    {
        if ($days < 1) {
            throw new RuntimeException('The backup retention window must be at least one day.');
        }

        $accessToken = $this->accessToken();
        $rootId = $this->findFolder(self::BACKUP_ROOT_FOLDER, $this->rootFolderId(), $accessToken);

        if ($rootId === null) {
            return 0;
        }

        $deleted = 0;
        $cutoff = now()->utc()->subDays($days)->format('Y-m-d\TH:i:s\Z');

        foreach ($this->folderIds($rootId, $accessToken) as $folderId) {
            foreach ($this->listFiles($folderId, $accessToken, "createdTime < '{$cutoff}'") as $fileId) {
                $this->deleteFile($fileId, $accessToken);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Newest backup file for one database, or null when none exists.
     *
     * @return array{id: string, name: string, size_bytes: int, created_time: string|null}|null
     */
    public function latestBackup(string $database): ?array
    {
        $accessToken = $this->accessToken();
        $rootId = $this->findFolder(self::BACKUP_ROOT_FOLDER, $this->rootFolderId() ?? 'root', $accessToken);

        if ($rootId === null) {
            return null;
        }

        $folderId = $this->findFolder($this->folderName($database), $rootId, $accessToken);

        if ($folderId === null) {
            return null;
        }

        $files = Http::withToken($accessToken)
            ->connectTimeout(10)
            ->timeout(30)
            ->get('https://www.googleapis.com/drive/v3/files', [
                'q' => "'{$folderId}' in parents and trashed = false",
                'fields' => 'files(id,name,size,createdTime)',
                'orderBy' => 'createdTime desc',
                'pageSize' => 1,
                'supportsAllDrives' => 'true',
                'includeItemsFromAllDrives' => 'true',
            ])
            ->throw()
            ->json('files');

        $file = is_array($files) ? ($files[0] ?? null) : null;

        if (! is_array($file) || ! is_string($file['id'] ?? null)) {
            return null;
        }

        return [
            'id' => $file['id'],
            'name' => (string) ($file['name'] ?? 'backup'),
            'size_bytes' => (int) ($file['size'] ?? 0),
            'created_time' => is_string($file['createdTime'] ?? null) ? $file['createdTime'] : null,
        ];
    }

    /**
     * Download a stored backup file to a local path, streaming to disk.
     */
    public function downloadFile(string $fileId, string $targetPath): void
    {
        $accessToken = $this->accessToken();

        $response = Http::withToken($accessToken)
            ->connectTimeout(10)
            ->timeout(1800)
            ->withOptions(['sink' => $targetPath])
            ->get('https://www.googleapis.com/drive/v3/files/'.$fileId.'?alt=media&supportsAllDrives=true')
            ->throw();

        // With Guzzle's "sink" option the body is streamed straight to disk.
        // Fake responses in tests never touch the sink, so fall back to the
        // in-memory body when the file is still missing.
        if (! is_file($targetPath) || filesize($targetPath) === 0) {
            $body = $response->body();

            if ($body !== '') {
                file_put_contents($targetPath, $body);
            }
        }

        if (! is_file($targetPath) || filesize($targetPath) === 0) {
            throw new RuntimeException('Google Drive returned an empty backup file.');
        }
    }

    private function ensureBackupFolder(string $database, string $accessToken): string
    {
        $rootFolderId = $this->rootFolderId();
        $backupRootId = $this->ensureFolder(self::BACKUP_ROOT_FOLDER, $rootFolderId, $accessToken);

        return $this->ensureFolder($this->folderName($database), $backupRootId, $accessToken);
    }

    private function rootFolderId(): ?string
    {
        if (! $this->usesServiceAccount()) {
            return null;
        }

        $folderId = config('services.google_drive.folder_id');

        if (! is_string($folderId) || $folderId === '') {
            throw new RuntimeException('Google Drive folder ID is not configured for the service account.');
        }

        return $folderId;
    }

    private function ensureFolder(string $name, ?string $parentId, string $accessToken): string
    {
        $existing = $this->findFolder($name, $parentId, $accessToken);

        if ($existing !== null) {
            return $existing;
        }

        $metadata = [
            'name' => $name,
            'mimeType' => 'application/vnd.google-apps.folder',
        ];

        if ($parentId !== null) {
            $metadata['parents'] = [$parentId];
        }

        $created = Http::withToken($accessToken)
            ->connectTimeout(10)
            ->timeout(30)
            ->post('https://www.googleapis.com/drive/v3/files?supportsAllDrives=true&fields=id', $metadata)
            ->throw()
            ->json('id');

        if (! is_string($created) || $created === '') {
            throw new RuntimeException('Google Drive did not return the created backup folder.');
        }

        return $created;
    }

    private function findFolder(string $name, ?string $parentId, string $accessToken): ?string
    {
        $escapedName = str_replace(['\\', "'"], ['\\\\', "\\'"], $name);

        $query = "name = '{$escapedName}' and mimeType = 'application/vnd.google-apps.folder' and trashed = false";
        $query .= $parentId === null ? " and 'root' in parents" : " and '{$parentId}' in parents";

        $files = Http::withToken($accessToken)
            ->connectTimeout(10)
            ->timeout(30)
            ->get('https://www.googleapis.com/drive/v3/files', [
                'q' => $query,
                'fields' => 'files(id)',
                'pageSize' => 1,
                'supportsAllDrives' => 'true',
                'includeItemsFromAllDrives' => 'true',
            ])
            ->throw()
            ->json('files');

        return is_array($files) && is_string($files[0]['id'] ?? null) ? $files[0]['id'] : null;
    }

    /**
     * @return list<string>
     */
    private function folderIds(string $parentId, string $accessToken): array
    {
        return array_merge([$parentId], $this->listFiles(
            $parentId,
            $accessToken,
            "mimeType = 'application/vnd.google-apps.folder'",
        ));
    }

    /**
     * @return list<string>
     */
    private function listFiles(string $parentId, string $accessToken, string $conditions): array
    {
        $files = [];
        $pageToken = null;

        do {
            $query = [
                'q' => "'{$parentId}' in parents and trashed = false and {$conditions}",
                'fields' => 'nextPageToken,files(id)',
                'pageSize' => 1000,
                'supportsAllDrives' => 'true',
                'includeItemsFromAllDrives' => 'true',
            ];

            if ($pageToken !== null) {
                $query['pageToken'] = $pageToken;
            }

            $response = Http::withToken($accessToken)
                ->connectTimeout(10)
                ->timeout(30)
                ->get('https://www.googleapis.com/drive/v3/files', $query)
                ->throw()
                ->json();

            foreach ((array) ($response['files'] ?? []) as $file) {
                if (is_string($file['id'] ?? null)) {
                    $files[] = $file['id'];
                }
            }

            $pageToken = $response['nextPageToken'] ?? null;
            $pageToken = is_string($pageToken) && $pageToken !== '' ? $pageToken : null;
        } while ($pageToken !== null);

        return $files;
    }

    private function deleteFile(string $fileId, string $accessToken): void
    {
        Http::withToken($accessToken)
            ->connectTimeout(10)
            ->timeout(30)
            ->delete('https://www.googleapis.com/drive/v3/files/'.$fileId.'?supportsAllDrives=true')
            ->throw();
    }

    private function folderName(string $database): string
    {
        $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', trim($database)) ?? '';

        return $name === '' ? 'database' : $name;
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
