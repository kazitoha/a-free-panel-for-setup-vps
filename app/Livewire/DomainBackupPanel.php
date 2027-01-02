<?php

namespace App\Livewire;

use App\Models\Domain;
use App\Models\DomainBackup;
use App\Services\Domains\DomainBackupManager;
use App\Services\Support\ActivityLogger;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Component;
use Throwable;

class DomainBackupPanel extends Component
{
    public Domain $domain;

    public ?string $error = null;

    public function mount(Domain $domain): void
    {
        $this->authorizeAdmin();
        $this->domain = $domain;
    }

    /**
     * @return Collection<int, DomainBackup>
     */
    public function backups()
    {
        return DomainBackup::query()
            ->where('domain_id', $this->domain->getKey())
            ->latest('id')
            ->limit(25)
            ->get();
    }

    public function createBackup(DomainBackupManager $manager): void
    {
        $this->authorizeAdmin();
        $this->error = null;

        try {
            $manager->request($this->domain, (string) (auth()->user()?->email ?? 'panel'));

            Notification::make()
                ->title('Site backup queued')
                ->body('The scheduler creates the archive within a minute (files, database and Caddy block).')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not queue the site backup')->body($exception->getMessage())->danger()->send();
        }
    }

    public function restoreBackup(int $backupId, DomainBackupManager $manager): void
    {
        $this->authorizeAdmin();
        $this->error = null;
        $backup = $this->findBackup($backupId);

        try {
            $manager->requestRestore($backup, (string) (auth()->user()?->email ?? 'panel'));

            Notification::make()
                ->title('Restore queued')
                ->body('The scheduler restores the site files and database from this backup within a minute.')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not queue the restore')->body($exception->getMessage())->danger()->send();
        }
    }

    public function deleteBackup(int $backupId, DomainBackupManager $manager, ActivityLogger $activity): void
    {
        $this->authorizeAdmin();
        $this->error = null;
        $backup = $this->findBackup($backupId);

        try {
            $manager->delete($backup);

            Notification::make()->title('Site backup deleted')->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not delete the backup')->body($exception->getMessage())->danger()->send();
        }
    }

    public function humanBytes(int|float|null $bytes): string
    {
        $bytes = (float) ($bytes ?? 0);
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;

        while ($bytes >= 1024 && $index < count($units) - 1) {
            $bytes /= 1024;
            $index++;
        }

        return $index === 0 ? number_format($bytes).' B' : number_format($bytes, 1).' '.$units[$index];
    }

    public function render(): View
    {
        return view('livewire.domain-backup-panel', [
            'backups' => $this->backups(),
        ]);
    }

    private function findBackup(int $id): DomainBackup
    {
        return DomainBackup::query()
            ->where('domain_id', $this->domain->getKey())
            ->findOrFail($id);
    }

    private function authorizeAdmin(): void
    {
        $user = auth()->user();

        if ($user?->isAdmin() ?? false) {
            return;
        }

        if ($user?->isClient() && $user->client_id !== null && (int) $this->domain->client_id === (int) $user->client_id) {
            return;
        }

        abort(403);
    }
}
