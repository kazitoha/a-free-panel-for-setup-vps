<?php

namespace App\Filament\Pages\Concerns;

use App\Models\FilePermissionChange;
use App\Services\Files\FileManager as FileManagerService;
use App\Services\Files\FilePermissionManager;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * Permission / ownership dialog for the File manager. Changes are queued and
 * applied by the restricted root helper from the CLI scheduler.
 */
trait ManagesFilePermissions
{
    public bool $permissionOpen = false;

    public string $permissionPath = '';

    public string $permissionLabel = '';

    public string $permissionMode = '';

    public string $permissionOwner = '';

    public string $permissionGroup = '';

    public bool $permissionRecursive = false;

    public function openPermissionEntry(int $index): void
    {
        $entry = $this->entries[$index] ?? null;

        if ($entry === null) {
            return;
        }

        if ($entry['protected']) {
            Notification::make()
                ->title('Protected path')
                ->body('This path is protected from permission changes.')
                ->warning()
                ->send();

            return;
        }

        $mode = (string) ($entry['permissions'] ?? '');

        if (preg_match('/^[0-7]{3,4}$/', $mode) === 1) {
            $mode = str_pad($mode, 4, '0', STR_PAD_LEFT);
        } else {
            $mode = '';
        }

        $owner = (string) ($entry['owner'] ?? '');
        $parts = explode(':', $owner, 2);

        $this->openPermissionDialog(
            $entry['path'],
            $entry['path'],
            $mode,
            $parts[0] !== '—' ? $parts[0] : '',
            isset($parts[1]) && $parts[1] !== '—' ? $parts[1] : '',
        );
    }

    public function openPermissionCurrent(): void
    {
        $this->openPermissionDialog(
            $this->path,
            $this->path === '' ? 'Root folder' : $this->path,
            '',
            '',
            '',
        );
    }

    public function closePermissions(): void
    {
        $this->permissionOpen = false;
        $this->permissionPath = '';
        $this->permissionLabel = '';
        $this->permissionMode = '';
        $this->permissionOwner = '';
        $this->permissionGroup = '';
        $this->permissionRecursive = false;
    }

    public function refreshPermissions(): void
    {
        // Triggers a render so the recent-changes list updates while the modal is open.
    }

    public function submitPermissionChange(FilePermissionManager $permissions, FileManagerService $files): void
    {
        $path = $this->permissionPath;

        try {
            $change = $permissions->request(
                $files,
                $this->root,
                $path,
                $this->permissionMode,
                $this->permissionOwner,
                $this->permissionGroup,
                $this->permissionRecursive,
                auth()->user()?->email ?? 'panel',
            );
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Permission change not queued')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->closePermissions();
        $this->reload($files);

        Notification::make()
            ->title('Permission change queued')
            ->body('The scheduler applies it as root within a minute. Refresh to see the new values.')
            ->success()
            ->send();
    }

    /**
     * @return Collection<int, FilePermissionChange>
     */
    public function recentPermissionChanges(): Collection
    {
        return FilePermissionChange::query()
            ->latest('id')
            ->limit(6)
            ->get();
    }

    private function openPermissionDialog(string $path, string $label, string $mode, string $owner, string $group): void
    {
        $this->closeEditor();
        $this->cancelRename();
        $this->cancelTransfer();
        $this->closePanels();

        $this->permissionOpen = true;
        $this->permissionPath = $path;
        $this->permissionLabel = $label;
        $this->permissionMode = $mode;
        $this->permissionOwner = $owner;
        $this->permissionGroup = $group;
        $this->permissionRecursive = false;
    }
}
