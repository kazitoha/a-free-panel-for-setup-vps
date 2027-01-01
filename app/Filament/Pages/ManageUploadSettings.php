<?php

namespace App\Filament\Pages;

use App\Services\Files\UploadSettings;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ManageUploadSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'File uploads';

    protected static ?string $title = 'File uploads';

    protected static ?string $slug = 'uploads';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.manage-upload-settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(UploadSettings $uploads): void
    {
        $this->form->fill([
            'file_manager_upload_max_mb' => $uploads->maxMegabytes(),
        ]);
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function form(Schema $schema): Schema
    {
        $uploads = app(UploadSettings::class);
        $serverMax = $uploads->serverMaxMegabytes();

        return $schema
            ->components([
                Section::make('File manager uploads')
                    ->description('Largest single file the File manager accepts. The browser size check, Livewire temporary uploads and server-side validation all use this value.')
                    ->schema([
                        TextInput::make('file_manager_upload_max_mb')
                            ->label('Maximum upload size')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue($serverMax > 0 ? $serverMax : 2048)
                            ->suffix('MB')
                            ->required()
                            ->helperText($serverMax > 0
                                ? 'This server allows up to '.$serverMax.' MB per upload (PHP upload_max_filesize / post_max_size).'
                                : 'This server does not report a PHP upload limit.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        $uploads = app(UploadSettings::class);
        $serverMax = $uploads->serverMaxMegabytes();
        $configured = $uploads->configuredMegabytes();

        $components = [];

        if ($serverMax > 0 && $configured > $serverMax) {
            $components[] = Callout::make('Configured limit is above the server limit')
                ->description('The panel is set to '.$configured.' MB, but PHP only accepts up to '.$serverMax.' MB per upload. Larger files will be rejected by the server; lower the value above.')
                ->warning();
        }

        $components[] = Form::make([EmbeddedSchema::make('form')])
            ->id('upload-settings-form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')
                        ->label('Save upload settings')
                        ->submit('save'),
                ]),
            ]);

        $components[] = Section::make('Server limits')
            ->description('Read from PHP-FPM. If the limit above cannot be raised enough, increase upload_max_filesize and post_max_size in the server\'s PHP configuration.')
            ->schema([
                Text::make('PHP upload_max_filesize: '.(ini_get('upload_max_filesize') ?: 'unknown')),
                Text::make('PHP post_max_size: '.(ini_get('post_max_size') ?: 'unknown')),
            ]);

        return $schema->components($components);
    }

    public function save(UploadSettings $uploads): void
    {
        $this->form->validate();

        $state = $this->form->getState();
        $megabytes = (int) $state['file_manager_upload_max_mb'];

        $uploads->saveMegabytes($megabytes);

        app(ActivityLogger::class)->log(
            'settings.update',
            'Updated file upload limit to '.$megabytes.' MB',
            ['file_manager_upload_max_mb' => $megabytes],
        );

        Notification::make()
            ->title('Upload limit saved')
            ->body('Files up to '.$megabytes.' MB can now be uploaded in the File manager.')
            ->success()
            ->send();
    }
}
