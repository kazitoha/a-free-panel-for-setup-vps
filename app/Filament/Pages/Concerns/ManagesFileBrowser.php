<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Files\FileManager as FileManagerService;
use Throwable;

/**
 * Directory listing, navigation and breadcrumb state for the File manager page.
 */
trait ManagesFileBrowser
{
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

    public function directorySize(): string
    {
        $files = array_filter($this->entries, fn (array $entry): bool => ! $entry['is_directory']);

        return FileManagerService::humanSize(array_sum(array_column($files, 'size')));
    }

    private function closePanels(): void
    {
        $this->creating = null;
        $this->uploadOpen = false;
        $this->newName = '';
        $this->uploads = [];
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
}
