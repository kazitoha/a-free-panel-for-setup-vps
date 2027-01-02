<?php

namespace App\Services\Files;

use App\Models\SftpUser;
use App\Services\Support\ActivityLogger;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class SftpUserManager
{
    public function __construct(private ActivityLogger $activity) {}

    public function agentPath(): string
    {
        return (string) config('panel.sftp_agent', '/usr/local/bin/panel-sftp');
    }

    public function available(): bool
    {
        return is_executable($this->agentPath());
    }

    public function create(string $username, string $password, ?int $domainId, string $requestedBy): SftpUser
    {
        $username = strtolower(trim($username));

        if (preg_match('/^[a-z][a-z0-9_-]{2,30}$/', $username) !== 1) {
            throw new RuntimeException('Username must start with a letter and be 3–31 characters (a-z, 0-9, _ -).');
        }

        $this->assertPassword($password);

        if (SftpUser::query()->where('username', $username)->exists()) {
            throw new RuntimeException("An SFTP user named {$username} already exists in the panel.");
        }

        $home = '/var/sftp/'.$username;
        $this->invoke(['ensure']);
        $this->invoke(['add', $username, $home], $password);

        $user = SftpUser::query()->create([
            'domain_id' => $domainId,
            'username' => $username,
            'home_path' => $home,
            'status' => 'active',
            'is_enabled' => true,
            'password_changed_at' => now(),
            'provisioned_at' => now(),
        ]);

        $this->activity->log('sftp.user.create', "Created SFTP user {$username}", [
            'username' => $username,
            'domain_id' => $domainId,
        ], subject: $user, actor: $requestedBy);

        return $user;
    }

    public function changePassword(SftpUser $user, string $password, string $requestedBy): void
    {
        $this->assertPassword($password);
        $this->invoke(['password', $user->username], $password);

        $user->update(['password_changed_at' => now()]);

        $this->activity->log('sftp.user.password', "Changed the password for SFTP user {$user->username}", [
            'username' => $user->username,
        ], subject: $user, actor: $requestedBy);
    }

    public function setEnabled(SftpUser $user, bool $enabled, string $requestedBy): void
    {
        $this->invoke([$enabled ? 'enable' : 'disable', $user->username]);

        $user->update(['is_enabled' => $enabled, 'status' => $enabled ? 'active' : 'disabled']);

        $this->activity->log('sftp.user.'.($enabled ? 'enable' : 'disable'), ($enabled ? 'Enabled' : 'Disabled')." SFTP user {$user->username}", [
            'username' => $user->username,
        ], subject: $user, actor: $requestedBy);
    }

    public function delete(SftpUser $user, string $requestedBy): void
    {
        $this->invoke(['delete', $user->username]);

        $username = $user->username;
        $user->delete();

        $this->activity->log('sftp.user.delete', "Deleted SFTP user {$username}", [
            'username' => $username,
        ], actor: $requestedBy);
    }

    private function assertPassword(string $password): void
    {
        if (strlen($password) < 8) {
            throw new RuntimeException('SFTP passwords must be at least 8 characters.');
        }

        if (str_contains($password, ':') || str_contains($password, "\n")) {
            throw new RuntimeException('SFTP passwords cannot contain a colon or newline.');
        }
    }

    /**
     * @param  list<string>  $arguments
     * @return array<string, mixed>
     */
    private function invoke(array $arguments, ?string $stdin = null): array
    {
        if (! $this->available()) {
            throw new RuntimeException('The restricted panel-sftp helper is not installed. Run sudo panel-deploy once.');
        }

        $prefix = config('panel.sftp_use_sudo', true) ? ['sudo', '-n'] : [];

        $process = new Process(
            [...$prefix, $this->agentPath(), ...$arguments],
            base_path(),
            null,
            $stdin !== null ? $stdin."\n" : null,
            120,
        );

        try {
            $process->run();
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not run the SFTP helper.', previous: $exception);
        }

        try {
            $response = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $error = trim($process->getErrorOutput());

            throw new RuntimeException(
                $error !== '' ? $error : 'The SFTP helper returned an invalid response.',
                previous: $exception,
            );
        }

        if (! $process->isSuccessful() || ! is_array($response) || ! ($response['ok'] ?? false)) {
            $message = is_array($response)
                ? (string) ($response['error'] ?? $response['message'] ?? 'The SFTP helper failed.')
                : trim($process->getErrorOutput());

            throw new RuntimeException($message !== '' ? $message : 'The SFTP helper failed.');
        }

        return $response;
    }
}
