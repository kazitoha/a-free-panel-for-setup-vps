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

    public string $sortBy = 'name';

    public string $sortDirection = 'asc';

    /**
     * Relative paths open as tabs; an empty string is the root directory.
     *
     * @var list<string>
     */
    public array $openTabs = [''];

    /**
     * Lazily calculated directory sizes, keyed by relative path.
     *
     * @var array<string, int>
     */
    public array $calculatedSizes = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $entries = [];

    public function updatedRoot(FileManagerService $files): void
    {
        $this->path = '';
        $this->openTabs = [''];
        $this->calculatedSizes = [];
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

        if (! in_array($path, $this->openTabs, true)) {
            $this->openTabs[] = $path;
        }

        $this->cancelRename();
        $this->closePanels();
        $this->resetSelection();
        $this->refreshEntries($files);
    }

    public function openTab(string $path, FileManagerService $files): void
    {
        $this->openDirectory($path, $files);
    }

    public function closeTab(int $index, FileManagerService $files): void
    {
        if (! isset($this->openTabs[$index])) {
            return;
        }

        $closing = $this->openTabs[$index];
        array_splice($this->openTabs, $index, 1);
        $this->openTabs = array_values($this->openTabs);

        if ($this->openTabs === []) {
            $this->openTabs = [''];
        }

        if ($closing === $this->path) {
            $next = $this->openTabs[min($index, count($this->openTabs) - 1)] ?? '';
            $this->openDirectory($next, $files);
        }
    }

    public function newTab(FileManagerService $files): void
    {
        if (! in_array('', $this->openTabs, true)) {
            array_unshift($this->openTabs, '');
        }

        $this->openDirectory('', $files);
    }

    public function sort(string $column, FileManagerService $files): void
    {
        if (! in_array($column, ['name', 'size', 'owner', 'modified'], true)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->refreshEntries($files);
    }

    public function calculateSize(int $index, FileManagerService $files): void
    {
        $entry = $this->entries[$index] ?? null;

        if ($entry === null || ! $entry['is_directory']) {
            return;
        }

        try {
            $this->calculatedSizes[$entry['path']] = $files->directorySize($this->root, $entry['path']);
        } catch (Throwable $exception) {
            $this->notifyError($exception);
        }
    }

    /**
     * Keeps open tabs pointing at the new location after a rename.
     */
    public function handleRenamedPath(string $from, string $to): void
    {
        $this->openTabs = array_values(array_map(function (string $tab) use ($from, $to): string {
            if ($tab === $from) {
                return $to;
            }

            if (str_starts_with($tab, $from.'/')) {
                return $to.substr($tab, strlen($from));
            }

            return $tab;
        }, $this->openTabs));
    }

    /**
     * Drops open tabs that pointed inside a deleted path.
     */
    public function forgetTabsUnder(string $path): void
    {
        $this->openTabs = array_values(array_filter(
            $this->openTabs,
            fn (string $tab): bool => $tab === '' || ($tab !== $path && ! str_starts_with($tab, $path.'/')),
        ));

        if ($this->openTabs === []) {
            $this->openTabs = [''];
        }

        foreach (array_keys($this->calculatedSizes) as $cachedPath) {
            if ($cachedPath === $path || str_starts_with($cachedPath, $path.'/')) {
                unset($this->calculatedSizes[$cachedPath]);
            }
        }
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
            $this->entries = $this->sortEntries($files->entries($this->root, $this->path, $this->showHidden));
        } catch (Throwable $exception) {
            $this->entries = [];
            $this->notifyError($exception);
        }

        $visiblePaths = array_column($this->entries, 'path');
        $this->selected = array_values(array_intersect($this->selected, $visiblePaths));
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function sortEntries(array $entries): array
    {
        $direction = $this->sortDirection === 'desc' ? -1 : 1;

        usort($entries, function (array $a, array $b) use ($direction): int {
            if ($a['is_directory'] !== $b['is_directory']) {
                return $a['is_directory'] ? -1 : 1;
            }

            $result = match ($this->sortBy) {
                'size' => ($a['size'] ?? 0) <=> ($b['size'] ?? 0),
                'modified' => strcmp((string) $a['modified_at'], (string) $b['modified_at']),
                'owner' => strcasecmp((string) $a['owner'], (string) $b['owner']),
                default => strnatcasecmp((string) $a['name'], (string) $b['name']),
            };

            if ($result === 0) {
                $result = strnatcasecmp((string) $a['name'], (string) $b['name']);
            }

            return $result * $direction;
        });

        return $entries;
    }
}
