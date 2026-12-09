<?php

namespace App\Filament\Pages;

use App\Services\FileManager as FileManagerService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use UnitEnum;

class FileManager extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolderOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'File manager';

    protected static ?string $title = 'File manager';

    protected static ?string $slug = 'files';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.file-manager';

    /**
     * @var array<string, string>
     */
    public array $roots = [];

    public string $root = '';

    public string $path = '';

    public bool $showHidden = false;

    /**
     * @var list<array<string, mixed>>
     */
    public array $entries = [];

    public string $newName = '';

    public bool $editorOpen = false;

    public string $editorPath = '';

    public string $editorContents = '';

    public string $renamingPath = '';

    public string $renameValue = '';

    public function mount(FileManagerService $files): void
    {
        $this->roots = $files->roots();
        $this->root = array_key_first($this->roots) ?? '';

        $this->refreshEntries($files);
    }

    public function updatedRoot(FileManagerService $files): void
    {
        $this->path = '';
        $this->closeEditor();
        $this->refreshEntries($files);
    }

    public function updatedShowHidden(FileManagerService $files): void
    {
        $this->refreshEntries($files);
    }

    public function openDirectory(string $path, FileManagerService $files): void
    {
        $this->path = $path;
        $this->cancelRename();
        $this->refreshEntries($files);
    }

    public function openEntry(int $index, FileManagerService $files): void
    {
        $entry = $this->entries[$index] ?? null;

        if ($entry === null) {
            return;
        }

        if ($entry['is_directory']) {
            $this->openDirectory($entry['path'], $files);
        } elseif ($entry['editable']) {
            $this->openFile($entry['path'], $files);
        }
    }

    public function openBreadcrumb(int $index, FileManagerService $files): void
    {
        $this->openDirectory($this->pathForBreadcrumb($index), $files);
    }

    public function goUp(FileManagerService $files): void
    {
        $this->path = $files->parentDirectory($this->path);
        $this->cancelRename();
        $this->refreshEntries($files);
    }

    public function reload(FileManagerService $files): void
    {
        $this->refreshEntries($files);
    }

    public function createFile(FileManagerService $files): void
    {
        $this->validateNewName();

        $relative = $files->join($this->path, trim($this->newName));

        try {
            $files->createFile($this->root, $relative);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->newName = '';
        $this->resetValidation();
        $this->refreshEntries($files);
        $this->openFile($relative, $files);
    }

    public function createFolder(FileManagerService $files): void
    {
        $this->validateNewName();

        $relative = $files->join($this->path, trim($this->newName));

        try {
            $files->createDirectory($this->root, $relative);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->newName = '';
        $this->resetValidation();
        $this->refreshEntries($files);

        Notification::make()
            ->title('Folder created')
            ->success()
            ->send();
    }

    public function openFile(string $path, FileManagerService $files): void
    {
        try {
            $this->editorContents = $files->read($this->root, $path);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->editorPath = $path;
        $this->editorOpen = true;
        $this->cancelRename();
    }

    public function saveFile(FileManagerService $files): void
    {
        $this->validate([
            'editorContents' => ['present', 'string', 'max:5242880'],
        ]);

        try {
            $files->write($this->root, $this->editorPath, $this->editorContents);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->refreshEntries($files);

        Notification::make()
            ->title('File saved')
            ->body($this->editorPath)
            ->success()
            ->send();
    }

    public function closeEditor(): void
    {
        $this->editorOpen = false;
        $this->editorPath = '';
        $this->editorContents = '';
        $this->resetValidation('editorContents');
    }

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
            $files->delete($this->root, $path);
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

        $this->refreshEntries($files);

        Notification::make()
            ->title('Deleted')
            ->body($path)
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

    public function download(string $path, FileManagerService $files): BinaryFileResponse
    {
        $absolutePath = $files->resolve($this->root, $path);

        abort_unless(is_file($absolutePath), 404);

        return response()->download($absolutePath, basename($absolutePath));
    }

    public function downloadEntry(int $index, FileManagerService $files): BinaryFileResponse
    {
        $entry = $this->entries[$index] ?? null;

        abort_if($entry === null || $entry['is_directory'], 404);

        return $this->download($entry['path'], $files);
    }

    /**
     * @return list<string>
     */
    public function breadcrumbs(): array
    {
        if ($this->path === '') {
            return [];
        }

        return explode('/', trim($this->path, '/'));
    }

    public function pathForBreadcrumb(int $index): string
    {
        return implode('/', array_slice($this->breadcrumbs(), 0, $index + 1));
    }

    public function directorySize(): string
    {
        $files = array_filter($this->entries, fn (array $entry): bool => ! $entry['is_directory']);

        return FileManagerService::humanSize(array_sum(array_column($files, 'size')));
    }

    private function refreshEntries(FileManagerService $files): void
    {
        if ($this->root === '') {
            $this->entries = [];

            return;
        }

        try {
            $this->entries = $files->entries($this->root, $this->path, $this->showHidden);
        } catch (Throwable $exception) {
            $this->entries = [];
            $this->notifyError($exception);
        }
    }

    private function validateNewName(): void
    {
        $this->validate([
            'newName' => ['required', 'string', 'max:255'],
        ]);
    }

    private function notifyError(Throwable $exception): void
    {
        Notification::make()
            ->title('File operation failed')
            ->body($exception->getMessage())
            ->danger()
            ->send();
    }
}
