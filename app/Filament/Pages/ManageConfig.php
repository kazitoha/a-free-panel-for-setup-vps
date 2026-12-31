<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Models\CaddyConfigChange;
use App\Services\Hosting\CaddyAgent;
use App\Services\Hosting\CaddyConfig;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Throwable;
use UnitEnum;

class ManageConfig extends Page
{
    use InteractsWithPanelTabs;

    private const TABS = ['editor', 'history'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCodeBracketSquare;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Web server config';

    protected static ?string $title = 'Web server configuration';

    protected static ?string $slug = 'caddy';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.manage-config';

    /**
     * @var list<array<string, mixed>>
     */
    public array $files = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $changes = [];

    public string $path = '';

    public string $contents = '';

    public string $original = '';

    public bool $agentAvailable = false;

    public bool $configReadable = false;

    public function mount(CaddyConfig $config, CaddyAgent $agent): void
    {
        $this->initializePanelTab('editor');
        $this->agentAvailable = $agent->available();

        $this->loadFiles($config);

        $this->path = $this->files[0]['path'] ?? '';
        $this->loadContents($config);
        $this->loadChanges();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function updatedPath(CaddyConfig $config): void
    {
        $this->loadContents($config);
    }

    public function reload(CaddyConfig $config): void
    {
        $this->loadFiles($config);
        $this->loadContents($config);
        $this->loadChanges();
    }

    public function save(CaddyConfig $config): void
    {
        $this->validate([
            'contents' => ['required', 'string', 'max:524288'],
        ]);

        try {
            $change = $config->request($this->path, $this->contents, (string) (auth()->user()?->email ?? 'panel'));
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Change not queued')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->original = $this->contents;
        $this->loadChanges();

        Notification::make()
            ->title('Change queued')
            ->body('The scheduler applies it within a minute: validate → backup → reload. Change #'.$change->getKey().'.')
            ->success()
            ->send();
    }

    public function discard(): void
    {
        $this->contents = $this->original;

        Notification::make()
            ->title('Draft discarded')
            ->success()
            ->send();
    }

    public function cancelChange(int $id, CaddyConfig $config): void
    {
        $change = CaddyConfigChange::query()->find($id);

        if ($change === null) {
            return;
        }

        try {
            $config->cancel($change);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not cancel')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->loadChanges();

        Notification::make()
            ->title('Change cancelled')
            ->success()
            ->send();
    }

    public function isDirty(): bool
    {
        return $this->contents !== $this->original;
    }

    private function loadFiles(CaddyConfig $config): void
    {
        $this->files = $config->files();

        if ($this->path !== '' && ! collect($this->files)->pluck('path')->contains($this->path)) {
            $this->path = $this->files[0]['path'] ?? '';
        }

        if ($this->path === '' && $this->files !== []) {
            $this->path = $this->files[0]['path'];
        }
    }

    private function loadContents(CaddyConfig $config): void
    {
        if ($this->path === '') {
            $this->contents = '';
            $this->original = '';
            $this->configReadable = false;

            return;
        }

        try {
            $this->contents = $config->read($this->path);
            $this->original = $this->contents;
            $this->configReadable = true;
        } catch (Throwable $exception) {
            $this->contents = '';
            $this->original = '';
            $this->configReadable = false;

            Notification::make()
                ->title('Could not read the Caddy file')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    private function loadChanges(): void
    {
        $this->changes = CaddyConfigChange::query()
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (CaddyConfigChange $change): array => [
                'id' => $change->getKey(),
                'target_path' => $change->target_path,
                'requested_by' => $change->requested_by,
                'status' => $change->status,
                'message' => $change->message,
                'created_at' => $change->created_at?->toDateTimeString(),
                'completed_at' => $change->completed_at?->toDateTimeString(),
            ])
            ->all();
    }
}
