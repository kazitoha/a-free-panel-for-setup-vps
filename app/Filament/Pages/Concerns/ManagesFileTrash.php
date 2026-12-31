<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Files\FileManager as FileManagerService;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Trash panel state and restore/delete-forever actions for the File manager page.
 */
trait ManagesFileTrash
{
    public bool $trashOpen = false;

    /**
     * @var list<array<string, mixed>>
     */
    public array $trashItems = [];

    public function toggleTrash(FileManagerService $files): void
    {
        $this->trashOpen = ! $this->trashOpen;

        if ($this->trashOpen) {
            $this->closePanels();
            $this->cancelRename();
        }

        $this->refreshTrash($files);
    }

    public function restoreTrash(string $id, FileManagerService $files): void
    {
        try {
            $path = $files->restore($id);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->audit('file.restore', 'Restored '.$path.' from the trash', [
            'root' => $this->root,
            'path' => $path,
        ]);

        $this->refreshEntries($files);
        $this->refreshTrash($files);

        Notification::make()
            ->title('Restored')
            ->body($path)
            ->success()
            ->send();
    }

    public function deleteTrashItem(string $id, FileManagerService $files): void
    {
        try {
            $files->deleteForever($id);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->audit('file.delete_forever', 'Permanently deleted trash item '.$id);

        $this->refreshTrash($files);

        Notification::make()
            ->title('Deleted permanently')
            ->success()
            ->send();
    }

    public function emptyTrash(FileManagerService $files): void
    {
        try {
            $count = $files->emptyTrash();
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->audit('file.empty_trash', 'Emptied the trash ('.$count.' '.Str::plural('item', $count).')');

        $this->refreshTrash($files);

        Notification::make()
            ->title($count === 0 ? 'Trash is already empty' : $count.' '.Str::plural('item', $count).' removed')
            ->success()
            ->send();
    }

    private function refreshTrash(FileManagerService $files): void
    {
        try {
            $this->trashItems = $files->trashItems();
        } catch (Throwable $exception) {
            $this->trashItems = [];
            $this->notifyError($exception);
        }
    }
}
