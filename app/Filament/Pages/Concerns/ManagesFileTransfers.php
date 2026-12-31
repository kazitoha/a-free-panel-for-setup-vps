<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Files\FileManager as FileManagerService;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Move/copy destination browsing and confirmation for the File manager page.
 */
trait ManagesFileTransfers
{
    public ?string $transferAction = null;

    public string $destinationPath = '';

    /**
     * @var list<array{name: string, path: string}>
     */
    public array $destinationFolders = [];

    public function beginTransfer(string $action, FileManagerService $files): void
    {
        if ($this->selected === []) {
            Notification::make()
                ->title('Select at least one item first')
                ->warning()
                ->send();

            return;
        }

        if (! in_array($action, ['move', 'copy'], true)) {
            return;
        }

        $this->transferAction = $action;
        $this->destinationPath = $this->path;
        $this->closePanels();
        $this->refreshDestinationFolders($files);
    }

    public function beginEntryTransfer(int $index, string $action, FileManagerService $files): void
    {
        $entry = $this->entries[$index] ?? null;

        if ($entry === null || $entry['protected']) {
            return;
        }

        $this->selected = [$entry['path']];
        $this->cancelRename();
        $this->beginTransfer($action, $files);
    }

    public function cancelTransfer(): void
    {
        $this->transferAction = null;
        $this->destinationPath = '';
        $this->destinationFolders = [];
    }

    public function browseDestination(string $path, FileManagerService $files): void
    {
        $this->destinationPath = $path;
        $this->refreshDestinationFolders($files);
    }

    public function destinationUp(FileManagerService $files): void
    {
        $this->destinationPath = $files->parentDirectory($this->destinationPath);
        $this->refreshDestinationFolders($files);
    }

    public function confirmTransfer(FileManagerService $files): void
    {
        $action = $this->transferAction;

        if ($action === null) {
            return;
        }

        $done = 0;
        $errors = [];
        $paths = $this->selected;

        foreach ($this->selected as $path) {
            try {
                $action === 'move'
                    ? $files->move($this->root, $path, $this->destinationPath)
                    : $files->copy($this->root, $path, $this->destinationPath);

                $done++;
            } catch (Throwable $exception) {
                $errors[] = basename($path).': '.$exception->getMessage();
            }
        }

        $this->refreshEntries($files);
        $this->resetSelection();

        if ($done > 0) {
            $this->audit(
                $action === 'move' ? 'file.move' : 'file.copy',
                ucfirst($action === 'move' ? 'moved' : 'copied').' '.$done.' '.Str::plural('item', $done).' to '.($this->destinationPath === '' ? '/' : $this->destinationPath),
                [
                    'root' => $this->root,
                    'destination' => $this->destinationPath,
                    'paths' => $paths,
                ],
            );
        }

        if ($errors !== []) {
            Notification::make()
                ->title($done === 0 ? 'Transfer failed' : $done.' moved or copied, some failed')
                ->body(implode("\n", $errors))
                ->danger()
                ->send();
        }

        if ($done > 0) {
            Notification::make()
                ->title($done.' '.Str::plural('item', $done).($action === 'move' ? ' moved' : ' copied'))
                ->body('Destination: '.($this->destinationPath === '' ? '/' : $this->destinationPath))
                ->success()
                ->send();
        }

        $this->cancelTransfer();
    }

    private function refreshDestinationFolders(FileManagerService $files): void
    {
        try {
            $this->destinationFolders = array_values(array_map(
                fn (array $entry): array => ['name' => $entry['name'], 'path' => $entry['path']],
                array_filter(
                    $files->entries($this->root, $this->destinationPath, false),
                    fn (array $entry): bool => $entry['is_directory'],
                ),
            ));
        } catch (Throwable $exception) {
            $this->destinationFolders = [];
            $this->notifyError($exception);
        }
    }
}
