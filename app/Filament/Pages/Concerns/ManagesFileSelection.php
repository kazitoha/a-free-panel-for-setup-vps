<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Files\FileManager as FileManagerService;

/**
 * Multi-select state for bulk actions in the File manager page.
 */
trait ManagesFileSelection
{
    /**
     * @var list<string>
     */
    public array $selected = [];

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

    private function resetSelection(): void
    {
        $this->selected = [];
        $this->cancelTransfer();
    }
}
