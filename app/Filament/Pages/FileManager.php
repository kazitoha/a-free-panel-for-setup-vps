<?php

namespace App\Filament\Pages;

use App\Services\Files\FileManager as FileManagerService;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use UnitEnum;

class FileManager extends Page
{
    use WithFileUploads;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolderOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'File manager';

    protected static ?string $title = 'File manager';

    protected static ?string $slug = 'files';

    protected static ?int $navigationSort = 2;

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

    public ?string $creating = null;

    public bool $uploadOpen = false;

    public bool $editorOpen = false;

    public string $editorPath = '';

    public string $editorContents = '';

    public string $renamingPath = '';

    public string $renameValue = '';

    /**
     * @var list<UploadedFile>
     */
    public array $uploads = [];

    public bool $overwriteOnExtract = false;

    public bool $trashOpen = false;

    /**
     * @var list<array<string, mixed>>
     */
    public array $trashItems = [];

    /**
     * @var list<string>
     */
    public array $selected = [];

    public ?string $transferAction = null;

    public string $destinationPath = '';

    /**
     * @var list<array{name: string, path: string}>
     */
    public array $destinationFolders = [];

    public function mount(FileManagerService $files): void
    {
        $this->roots = $files->roots();
        $this->root = array_key_first($this->roots) ?? '';

        $this->refreshEntries($files);
        $this->refreshTrash($files);
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function updatedRoot(FileManagerService $files): void
    {
        $this->path = '';
        $this->closeEditor();
        $this->closePanels();
        $this->resetSelection();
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
        $this->closePanels();
        $this->resetSelection();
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
        if ($this->path === '') {
            return;
        }

        $this->path = $files->parentDirectory($this->path);
        $this->cancelRename();
        $this->closePanels();
        $this->resetSelection();
        $this->refreshEntries($files);
    }

    public function reload(FileManagerService $files): void
    {
        $this->refreshEntries($files);
        $this->refreshTrash($files);
    }

    public function beginCreate(string $type): void
    {
        if (! in_array($type, ['file', 'folder'], true)) {
            return;
        }

        $this->creating = $type;
        $this->uploadOpen = false;
        $this->newName = '';
        $this->cancelRename();
        $this->resetValidation();
    }

    public function cancelCreate(): void
    {
        $this->creating = null;
        $this->newName = '';
        $this->resetValidation();
    }

    public function toggleUpload(): void
    {
        $this->uploadOpen = ! $this->uploadOpen;

        if ($this->uploadOpen) {
            $this->creating = null;
            $this->resetValidation();
        } else {
            $this->uploads = [];
            $this->resetValidation();
        }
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

        $this->audit('file.create', 'Created file '.$relative);

        $this->newName = '';
        $this->creating = null;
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

        $this->audit('file.create_directory', 'Created folder '.$relative);

        $this->newName = '';
        $this->creating = null;
        $this->resetValidation();
        $this->refreshEntries($files);

        Notification::make()
            ->title('Folder created')
            ->success()
            ->send();
    }

    public function uploadFiles(FileManagerService $files): void
    {
        $this->validate([
            'uploads' => ['required', 'array', 'min:1'],
            'uploads.*' => ['file', 'max:'.(int) config('panel.file_manager_upload_max_kb')],
        ]);

        $saved = [];
        $errors = [];

        foreach ($this->uploads as $upload) {
            if (! $upload instanceof UploadedFile) {
                continue;
            }

            try {
                $saved[] = $files->upload($this->root, $this->path, $upload);
            } catch (Throwable $exception) {
                $errors[] = $upload->getClientOriginalName().': '.$exception->getMessage();
            }
        }

        $this->uploads = [];
        $this->uploadOpen = false;
        $this->resetValidation('uploads');
        $this->refreshEntries($files);

        if ($saved !== []) {
            $this->audit('file.upload', 'Uploaded '.count($saved).' '.Str::plural('file', count($saved)).' to '.($this->path === '' ? '/' : $this->path), [
                'root' => $this->root,
                'directory' => $this->path,
                'files' => $saved,
            ]);
        }

        if ($errors !== []) {
            Notification::make()
                ->title($saved === [] ? 'Upload failed' : 'Some files were not uploaded')
                ->body(implode("\n", $errors))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(count($saved).' '.Str::plural('file', count($saved)).' uploaded')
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
        $this->closePanels();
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

        $this->audit('file.update', 'Edited file '.$this->editorPath, [
            'root' => $this->root,
            'path' => $this->editorPath,
            'bytes' => strlen($this->editorContents),
        ]);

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

    public function selectAll(FileManagerService $files): void
    {
        $this->refreshEntries($files);

        $this->selected = array_values(array_map(
            fn (array $entry): string => $entry['path'],
            array_filter($this->entries, fn (array $entry): bool => ! $entry['protected']),
        ));
    }

    public function clearSelection(): void
    {
        $this->resetSelection();
    }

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

    public function toggleSelectAll(FileManagerService $files): void
    {
        if ($this->allSelected()) {
            $this->clearSelection();

            return;
        }

        $this->selectAll($files);
    }

    public function allSelected(): bool
    {
        $paths = array_values(array_map(
            fn (array $entry): string => $entry['path'],
            array_filter($this->entries, fn (array $entry): bool => ! $entry['protected']),
        ));

        if ($paths === [] || $this->selected === []) {
            return false;
        }

        return array_diff($paths, $this->selected) === [] && count($this->selected) >= count($paths);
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

    public function bulkTrash(FileManagerService $files): void
    {
        if ($this->selected === []) {
            return;
        }

        $done = 0;
        $errors = [];
        $paths = $this->selected;

        foreach ($this->selected as $path) {
            try {
                $files->trash($this->root, $path);
                $done++;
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

    public function bulkZip(FileManagerService $files): ?BinaryFileResponse
    {
        if ($this->selected === []) {
            return null;
        }

        $name = basename($this->path) ?: basename($this->root);

        return $this->zipPaths($files, $this->selected, $name.'-selection');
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

    public function zipEntry(int $index, FileManagerService $files): ?BinaryFileResponse
    {
        $entry = $this->entries[$index] ?? null;

        if ($entry === null) {
            return null;
        }

        return $this->zipPaths($files, [$entry['path']], $entry['name']);
    }

    public function zipCurrent(FileManagerService $files): ?BinaryFileResponse
    {
        if ($this->entries === []) {
            Notification::make()
                ->title('This folder is empty')
                ->warning()
                ->send();

            return null;
        }

        $paths = array_column($this->entries, 'path');
        $name = basename($this->path) ?: basename($this->root);

        return $this->zipPaths($files, $paths, $name);
    }

    public function extractEntry(int $index, FileManagerService $files): void
    {
        $entry = $this->entries[$index] ?? null;

        if ($entry === null || $entry['is_directory']) {
            return;
        }

        try {
            $result = $files->extract($this->root, $entry['path'], $this->overwriteOnExtract);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return;
        }

        $this->refreshEntries($files);

        $this->audit('file.extract', 'Extracted '.$entry['path'], [
            'root' => $this->root,
            'path' => $entry['path'],
            'extracted' => $result['extracted'],
            'skipped' => $result['skipped'],
        ]);

        Notification::make()
            ->title($result['extracted'].' '.Str::plural('file', $result['extracted']).' extracted')
            ->body($result['skipped'] > 0
                ? $result['skipped'].' protected entries were skipped (.env, vendor, …).'
                : 'Extracted next to the archive.')
            ->success()
            ->send();
    }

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

    /**
     * Maps a directory entry to an icon and colour tone for the listing.
     *
     * @param  array<string, mixed>  $entry
     * @return array{icon: string, tone: string}
     */
    public function entryVisual(array $entry): array
    {
        if ($entry['is_directory']) {
            return ['icon' => 'heroicon-s-folder', 'tone' => 'folder'];
        }

        $extension = strtolower(pathinfo((string) $entry['name'], PATHINFO_EXTENSION));

        return match (true) {
            in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp', 'avif'], true) => ['icon' => 'heroicon-s-photo', 'tone' => 'image'],
            in_array($extension, ['zip', 'tar', 'gz', 'tgz', 'rar', '7z', 'bz2', 'xz'], true) => ['icon' => 'heroicon-s-archive-box', 'tone' => 'archive'],
            in_array($extension, ['php', 'phtml', 'js', 'mjs', 'cjs', 'ts', 'jsx', 'tsx', 'vue', 'py', 'rb', 'go', 'rs', 'java', 'c', 'cpp', 'h', 'sh', 'bash', 'css', 'scss', 'json', 'yml', 'yaml', 'xml'], true) => ['icon' => 'heroicon-s-code-bracket', 'tone' => 'code'],
            in_array($extension, ['mp4', 'mkv', 'mov', 'webm', 'avi'], true) => ['icon' => 'heroicon-s-film', 'tone' => 'media'],
            in_array($extension, ['mp3', 'wav', 'ogg', 'flac', 'm4a'], true) => ['icon' => 'heroicon-s-musical-note', 'tone' => 'media'],
            in_array($extension, ['csv', 'tsv', 'xls', 'xlsx'], true) => ['icon' => 'heroicon-s-table-cells', 'tone' => 'table'],
            default => ['icon' => 'heroicon-s-document-text', 'tone' => 'file'],
        };
    }

    public function editorLanguage(): string
    {
        return match (strtolower(pathinfo($this->editorPath, PATHINFO_EXTENSION))) {
            'php', 'phtml' => 'php',
            'js', 'mjs', 'cjs', 'ts' => 'javascript',
            'css' => 'css',
            'html', 'htm' => 'html',
            'json' => 'json',
            'md', 'markdown' => 'markdown',
            default => 'text',
        };
    }

    public function directorySize(): string
    {
        $files = array_filter($this->entries, fn (array $entry): bool => ! $entry['is_directory']);

        return FileManagerService::humanSize(array_sum(array_column($files, 'size')));
    }

    /**
     * @param  list<string>  $paths
     */
    private function zipPaths(FileManagerService $files, array $paths, string $name): ?BinaryFileResponse
    {
        try {
            $archive = $files->archive($this->root, $paths);
        } catch (Throwable $exception) {
            $this->notifyError($exception);

            return null;
        }

        $downloadName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?: 'archive';

        return response()
            ->download($archive, trim($downloadName, '-').'.zip')
            ->deleteFileAfterSend(true);
    }

    private function resetSelection(): void
    {
        $this->selected = [];
        $this->cancelTransfer();
    }

    private function closePanels(): void
    {
        $this->creating = null;
        $this->uploadOpen = false;
        $this->newName = '';
        $this->uploads = [];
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

        $visiblePaths = array_column($this->entries, 'path');
        $this->selected = array_values(array_intersect($this->selected, $visiblePaths));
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

    /**
     * @param  array<string, mixed>  $properties
     */
    private function audit(string $event, string $description, array $properties = []): void
    {
        app(ActivityLogger::class)->log($event, $description, [
            'root' => $this->root,
            ...$properties,
        ]);
    }
}
