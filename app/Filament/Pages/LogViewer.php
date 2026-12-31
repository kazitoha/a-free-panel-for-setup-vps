<?php

namespace App\Filament\Pages;

use App\Services\Files\FileManager;
use App\Services\Files\LogViewer as LogViewerService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use UnitEnum;

class LogViewer extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Monitoring';

    protected static ?string $navigationLabel = 'Logs';

    protected static ?string $title = 'Log viewer';

    protected static ?string $slug = 'logs';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.log-viewer';

    /**
     * @var list<array<string, mixed>>
     */
    public array $files = [];

    public string $file = '';

    public int $lines = 300;

    public string $level = 'all';

    public string $search = '';

    public bool $autoRefresh = false;

    /**
     * @var list<array<string, mixed>>
     */
    public array $entries = [];

    public string $fileSize = '0 B';

    public function mount(LogViewerService $logs): void
    {
        $this->loadFiles($logs);

        $requested = (string) request()->query('file', '');
        $this->file = $this->fileExists($requested) ? $requested : ($this->files[0]['path'] ?? '');

        $this->reload(logs: $logs);
    }

    public function updatedFile(LogViewerService $logs): void
    {
        $this->reload(logs: $logs);
    }

    public function updatedLines(LogViewerService $logs): void
    {
        $this->reload(logs: $logs);
    }

    public function updatedLevel(LogViewerService $logs): void
    {
        $this->reload(logs: $logs);
    }

    public function updatedSearch(LogViewerService $logs): void
    {
        $this->reload(logs: $logs);
    }

    public function reload(LogViewerService $logs): void
    {
        if ($this->file === '') {
            $this->entries = [];

            return;
        }

        try {
            $this->entries = $logs->entries($this->file, $this->lines, $this->search, $this->level);
            $this->fileSize = FileManager::humanSize((int) (@filesize($this->file) ?: 0));
        } catch (Throwable $exception) {
            $this->entries = [];

            Notification::make()
                ->title('Could not read the log')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    public function clearFile(LogViewerService $logs): void
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);

        try {
            $logs->clear($this->file);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not clear the log')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->reload($logs);

        Notification::make()
            ->title('Log cleared')
            ->body(basename($this->file))
            ->success()
            ->send();
    }

    public function downloadFile(LogViewerService $logs): ?BinaryFileResponse
    {
        try {
            $path = $logs->validatePath($this->file);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not download the log')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        }

        return response()->download($path, basename($path));
    }

    public function levelTone(string $level): string
    {
        return match ($level) {
            'emergency', 'alert', 'critical', 'error' => 'danger',
            'warning', 'notice' => 'warning',
            'info' => 'info',
            'debug' => 'gray',
            default => 'gray',
        };
    }

    private function loadFiles(LogViewerService $logs): void
    {
        try {
            $this->files = $logs->files();
        } catch (Throwable $exception) {
            $this->files = [];
        }
    }

    private function fileExists(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        foreach ($this->files as $file) {
            if ($file['path'] === $path) {
                return true;
            }
        }

        return false;
    }
}
