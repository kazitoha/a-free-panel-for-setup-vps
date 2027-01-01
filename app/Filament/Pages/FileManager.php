<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ManagesFileArchives;
use App\Filament\Pages\Concerns\ManagesFileBrowser;
use App\Filament\Pages\Concerns\ManagesFileCreation;
use App\Filament\Pages\Concerns\ManagesFileEditor;
use App\Filament\Pages\Concerns\ManagesFilePermissions;
use App\Filament\Pages\Concerns\ManagesFileRenamesAndDeletes;
use App\Filament\Pages\Concerns\ManagesFileSelection;
use App\Filament\Pages\Concerns\ManagesFileTerminal;
use App\Filament\Pages\Concerns\ManagesFileTransfers;
use App\Filament\Pages\Concerns\ManagesFileTrash;
use App\Services\Files\FileManager as FileManagerService;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\WithFileUploads;
use Throwable;
use UnitEnum;

class FileManager extends Page
{
    use ManagesFileArchives;
    use ManagesFileBrowser;
    use ManagesFileCreation;
    use ManagesFileEditor;
    use ManagesFilePermissions;
    use ManagesFileRenamesAndDeletes;
    use ManagesFileSelection;
    use ManagesFileTerminal;
    use ManagesFileTransfers;
    use ManagesFileTrash;
    use WithFileUploads;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolderOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'File manager';

    protected static ?string $title = 'File manager';

    protected static ?string $slug = 'files';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.file-manager';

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
