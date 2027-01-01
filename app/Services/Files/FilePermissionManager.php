<?php

namespace App\Services\Files;

use App\Models\FilePermissionChange;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Queues chmod/chown requests for the File manager and applies them through
 * the root-owned panel-files helper from the CLI scheduler. PHP-FPM cannot
 * chown files because it runs as www-data.
 */
class FilePermissionManager
{
    public function __construct(
        private FilePermissionAgent $agent,
        private ActivityLogger $activity,
    ) {}

    public function request(
        FileManager $files,
        string $root,
        string $relative,
        ?string $mode,
        ?string $owner,
        ?string $group,
        bool $recursive,
        string $requestedBy,
    ): FilePermissionChange {
        $relative = trim($relative, '/');
        $mode = $this->normalizeMode($mode);
        $owner = $this->normalizeAccount($owner, 'owner');
        $group = $this->normalizeAccount($group, 'group');

        if ($mode === null && $owner === null && $group === null) {
            throw new InvalidArgumentException('Enter a mode, an owner, or a group to change.');
        }

        if ($relative !== '' && $files->isProtected($relative)) {
            throw new InvalidArgumentException('That path is protected from permission changes. Unprotect it in the panel configuration first.');
        }

        $absolute = $files->resolve($root, $relative);

        $change = FilePermissionChange::query()->create([
            'root' => $root,
            'path' => $relative,
            'mode' => $mode,
            'owner' => $owner,
            'group' => $group,
            'recursive' => $recursive,
            'requested_by' => $requestedBy,
            'status' => FilePermissionChange::STATUS_REQUESTED,
        ]);

        $this->activity->log(
            'file.permission.request',
            'Queued a permission change for '.($relative === '' ? $root : $relative),
            $this->activityProperties($change, $absolute),
            subject: $change,
            actor: $requestedBy,
        );

        return $change;
    }

    public function processRequested(): int
    {
        $lock = Cache::lock('file-permission-changes-runner', 300);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $pending = FilePermissionChange::query()
                ->where('status', FilePermissionChange::STATUS_REQUESTED)
                ->oldest('id')
                ->get();

            foreach ($pending as $change) {
                $change->update(['status' => FilePermissionChange::STATUS_RUNNING]);
                $absolute = $change->path;

                try {
                    $files = app(FileManager::class);
                    $absolute = $files->resolve($change->root, $change->path);

                    if (! file_exists($absolute) && ! is_link($absolute)) {
                        throw new \RuntimeException('The path no longer exists on the server.');
                    }

                    $response = $this->agent->apply([
                        'path' => $absolute,
                        'mode' => $change->mode,
                        'owner' => $change->owner,
                        'group' => $change->group,
                        'recursive' => $change->recursive,
                    ]);

                    $change->update([
                        'status' => FilePermissionChange::STATUS_SUCCESS,
                        'message' => (string) ($response['message'] ?? 'Permissions updated.'),
                        'output' => Str::limit((string) ($response['output'] ?? ''), 4000),
                        'completed_at' => now(),
                    ]);

                    $this->activity->log(
                        'file.permission.apply',
                        'Applied permission change to '.($change->path === '' ? $change->root : $change->path),
                        $this->activityProperties($change, $absolute),
                        subject: $change,
                    );
                } catch (Throwable $exception) {
                    report($exception);

                    $change->update([
                        'status' => FilePermissionChange::STATUS_FAILED,
                        'message' => Str::limit($exception->getMessage(), 500),
                        'completed_at' => now(),
                    ]);

                    $this->activity->log(
                        'file.permission.apply',
                        'Failed to apply permission change to '.($change->path === '' ? $change->root : $change->path),
                        [...$this->activityProperties($change, $absolute), 'error' => $exception->getMessage()],
                        subject: $change,
                    );
                }
            }

            return $pending->count();
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function activityProperties(FilePermissionChange $change, string $path): array
    {
        return [
            'path' => $path,
            'mode' => $change->mode,
            'owner' => $change->owner,
            'group' => $change->group,
            'recursive' => $change->recursive,
        ];
    }

    private function normalizeMode(?string $mode): ?string
    {
        $mode = trim((string) $mode);

        if ($mode === '') {
            return null;
        }

        if (preg_match('/^0?[0-7]{3}$/', $mode) !== 1) {
            throw new InvalidArgumentException('Mode must be an octal permission such as 644 or 0755.');
        }

        return str_pad($mode, 4, '0', STR_PAD_LEFT);
    }

    private function normalizeAccount(?string $value, string $label): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^(?:[a-z_][a-z0-9_-]{0,31}|[0-9]{1,10})$/i', $value) !== 1) {
            throw new InvalidArgumentException('The '.$label.' must be a valid user/group name or numeric id.');
        }

        return $value;
    }
}
