<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Files\FileManager as FileManagerService;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Rename, single delete and bulk trash actions for the File manager page.
 */
trait ManagesFileRenamesAndDeletes
{
    public string $renamingPath = '';

    public string $renameValue = '';

    public function startRename(string $path): void
    {
        $this->renamingPath = $path;
        $this->renameValue = basename($path);
        $this->resetValidation();
    }

    public function startRenameEntry(int $index): void
    {
        $entry = $this->entries[$index] ?? null;

        if ($entry === null) {
            return;
        }

        $this->startRename($entry['path']);
    }

    public function cancelRename(): void
    {
        $this->renamingPath = '';
        $this->renameValue = '';
    }

    public function renameItem(FileManagerService $files): void
    {
        $this->validate([
            'renameValue' => ['required', 'string', 'max:255'],
        ]);

        try {
            $newPath = $files->rename($this->root, $this->renamingPath, trim($this->renameValue));
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        if ($this->editorPath !== '' && $this->editorPath === $this->renamingPath) {
            $this->editorPath = $newPath;
        }

        $this->handleRenamedPath($this->renamingPath, $newPath);

        $this->audit('file.rename', 'Renamed '.$this->renamingPath.' to '.$newPath, [
            'root' => $this->root,
            'from' => $this->renamingPath,
            'to' => $newPath,
        ]);

        $this->cancelRename();
        $this->refreshEntries($files);

        Notification::make()
            ->title('Renamed')
            ->success()
            ->send();
    }

    public function deleteItem(string $path, FileManagerService $files): void
    {
        try {
            $files->trash($this->root, $path);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        if ($this->editorPath === $path || str_starts_with($this->editorPath, $path.'/')) {
            $this->closeEditor();
        }

        if ($this->renamingPath === $path || str_starts_with($this->renamingPath, $path.'/')) {
            $this->cancelRename();
        }

        $this->forgetTabsUnder($path);

        $this->audit('file.delete', 'Moved '.$path.' to the trash', [
            'root' => $this->root,
            'path' => $path,
        ]);

        $this->refreshEntries($files);
        $this->refreshTrash($files);

        Notification::make()
            ->title('Moved to trash')
            ->body($path.' — restore it from the Trash section below.')
            ->success()
            ->send();
    }

    public function deleteEntry(int $index, FileManagerService $files): void
    {
        $entry = $this->entries[$index] ?? null;

        if ($entry === null) {
            return;
        }

        $this->deleteItem($entry['path'], $files);
    }

    public function bulkTrash(FileManagerService $files): void
    {
        if ($this->selected === []) {
            return;
        }

        $done = 0;
        $errors = [];
        $paths = $this->selected;

        $removedPaths = [];

        foreach ($this->selected as $path) {
            try {
                $files->trash($this->root, $path);
                $done++;
                $removedPaths[] = $path;
            } catch (Throwable $exception) {
                $errors[] = basename($path).': '.$exception->getMessage();
            }
        }

        if ($done > 0) {
            $this->audit('file.delete', 'Moved '.$done.' '.Str::plural('item', $done).' to the trash', [
                'root' => $this->root,
                'paths' => $paths,
            ]);
        }

        if ($this->editorPath !== '' && in_array($this->editorPath, $this->selected, true)) {
            $this->closeEditor();
        }

        foreach ($removedPaths as $path) {
            $this->forgetTabsUnder($path);
        }

        $this->refreshEntries($files);
        $this->refreshTrash($files);
        $this->resetSelection();

        if ($errors !== []) {
            Notification::make()
                ->title($done === 0 ? 'Nothing was deleted' : $done.' moved to trash, some failed')
                ->body(implode("\n", $errors))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title($done.' '.Str::plural('item', $done).' moved to trash')
            ->success()
            ->send();
    }
}
