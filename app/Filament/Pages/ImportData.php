<?php

namespace App\Filament\Pages;

use App\Services\Operations\MigrationImporter;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Livewire\WithFileUploads;
use Throwable;
use UnitEnum;

class ImportData extends Page
{
    use WithFileUploads;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Import / migrate';

    protected static ?string $title = 'Import / migrate';

    protected static ?string $slug = 'import';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.import-data';

    public string $csvText = '';

    public string $zoneDomain = '';

    public string $zoneText = '';

    public $sqlFile = null;

    public ?string $resultTitle = null;

    public ?string $resultSummary = null;

    /**
     * @var list<string>
     */
    public array $resultErrors = [];

    public ?string $error = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function importCsv(MigrationImporter $importer): void
    {
        $this->resetResult();
        $this->validate(['csvText' => ['required', 'string', 'max:100000']]);

        try {
            $result = $importer->importCsv($this->csvText, (string) (auth()->user()?->email ?? 'panel'));
            $this->resultTitle = 'CSV import finished';
            $this->resultSummary = "{$result['imported']} imported, {$result['skipped']} skipped.";
            $this->resultErrors = $result['errors'];
            $this->csvText = '';
            Notification::make()->title($this->resultTitle)->body($this->resultSummary)->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('CSV import failed')->body($exception->getMessage())->danger()->send();
        }
    }

    public function importZone(MigrationImporter $importer): void
    {
        $this->resetResult();
        $this->validate([
            'zoneDomain' => ['required', 'string', 'max:253'],
            'zoneText' => ['required', 'string', 'max:100000'],
        ]);

        try {
            $result = $importer->importZone($this->zoneDomain, $this->zoneText, (string) (auth()->user()?->email ?? 'panel'));
            $this->resultTitle = 'DNS zone import finished';
            $this->resultSummary = "{$result['created']} records created, {$result['existing']} already existed.";
            $this->resultErrors = $result['errors'];
            $this->zoneText = '';
            Notification::make()->title($this->resultTitle)->body($this->resultSummary)->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('DNS zone import failed')->body($exception->getMessage())->danger()->send();
        }
    }

    public function importSql(MigrationImporter $importer): void
    {
        $this->resetResult();
        $this->validate(['sqlFile' => ['required', 'file', 'max:10240']]);

        try {
            $contents = (string) $this->sqlFile->get();

            if (strlen($contents) > 20_000_000) {
                throw new \RuntimeException('The SQL dump is larger than 20 MB.');
            }

            $result = $importer->importIspConfigSql($contents, (string) (auth()->user()?->email ?? 'panel'));
            $this->resultTitle = 'ISPConfig import finished';
            $this->resultSummary = sprintf(
                '%d domains imported, %d skipped, %d DNS records created.',
                $result['domains_imported'],
                $result['domains_skipped'],
                $result['records_created'],
            );
            $this->resultErrors = $result['errors'];
            $this->sqlFile = null;
            Notification::make()->title($this->resultTitle)->body($this->resultSummary)->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('SQL import failed')->body($exception->getMessage())->danger()->send();
        }
    }

    public function successMessage(): ?HtmlString
    {
        return $this->resultSummary !== null ? new HtmlString(e($this->resultSummary)) : null;
    }

    private function resetResult(): void
    {
        $this->error = null;
        $this->resultTitle = null;
        $this->resultSummary = null;
        $this->resultErrors = [];
        $this->resetValidation();
    }
}
