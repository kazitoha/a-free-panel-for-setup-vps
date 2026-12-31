<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Files\FileManager as FileManagerService;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Download, zip and extract actions for the File manager page.
 */
trait ManagesFileArchives
{
    public bool $overwriteOnExtract = false;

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
}
