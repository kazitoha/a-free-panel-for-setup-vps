<?php

namespace App\Filament\Resources\Sites\Schemas;

use App\Models\Site;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class SiteForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Site')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('name')
                                ->required(),

                            TextInput::make('url')
                                ->label('URL or host')
                                ->helperText('HTTP sites: full URL (https://example.com). TCP checks: host or URL, e.g. example.com')
                                ->required(),

                            TextInput::make('type')
                                ->required()
                                ->default('laravel'),

                            TextInput::make('server')
                                ->required()
                                ->default('vps-1'),

                            TextInput::make('document_root'),

                            TextInput::make('php_version'),

                            TextInput::make('sort_order')
                                ->numeric()
                                ->default(0),

                            TextInput::make('response_threshold_ms')
                                ->label('Slow response threshold (ms)')
                                ->numeric()
                                ->minValue(50)
                                ->maxValue(600000)
                                ->helperText('Optional. Raises a warning incident when the site responds slower than this.'),
                        ]),

                        Grid::make(2)->schema([
                            Toggle::make('is_active')
                                ->label('Monitoring active')
                                ->helperText('When off, the panel stops checking this site.')
                                ->default(true)
                                ->required(),

                            Toggle::make('notifications_enabled')
                                ->label('Send notifications')
                                ->helperText('Turn off for sites that are uploaded but not live, so down/SSL alerts are not sent.')
                                ->default(true)
                                ->required(),
                        ]),

                        Textarea::make('notes')
                            ->columnSpanFull(),
                    ]),

                Section::make('Check settings')
                    ->description('Choose between an HTTP request check (status, keyword, method) and a TCP port check.')
                    ->schema([
                        Grid::make(3)->schema([
                            Select::make('check_type')
                                ->label('Check type')
                                ->options([
                                    Site::CHECK_HTTP => 'HTTP request',
                                    Site::CHECK_TCP => 'TCP port',
                                ])
                                ->default(Site::CHECK_HTTP)
                                ->live()
                                ->required(),

                            TextInput::make('port')
                                ->label('TCP port')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(65535)
                                ->placeholder('443 / 80')
                                ->helperText('Only for TCP checks. Blank = from the URL scheme.')
                                ->visible(fn (Get $get): bool => $get('check_type') === Site::CHECK_TCP),

                            Select::make('method')
                                ->label('HTTP method')
                                ->options([
                                    'GET' => 'GET',
                                    'POST' => 'POST',
                                    'HEAD' => 'HEAD',
                                    'PUT' => 'PUT',
                                    'PATCH' => 'PATCH',
                                    'DELETE' => 'DELETE',
                                    'OPTIONS' => 'OPTIONS',
                                ])
                                ->default('GET')
                                ->visible(fn (Get $get): bool => $get('check_type') !== Site::CHECK_TCP),

                            TextInput::make('expected_status')
                                ->label('Expected status')
                                ->numeric()
                                ->minValue(100)
                                ->maxValue(599)
                                ->placeholder('200-399')
                                ->helperText('Blank accepts any 2xx/3xx response.')
                                ->visible(fn (Get $get): bool => $get('check_type') !== Site::CHECK_TCP),
                        ]),

                        Grid::make(2)->schema([
                            TextInput::make('keyword')
                                ->label('Keyword in response')
                                ->maxLength(255)
                                ->helperText('Optional. The response body must contain (or must not contain) this text.')
                                ->visible(fn (Get $get): bool => $get('check_type') !== Site::CHECK_TCP),

                            Toggle::make('keyword_absent')
                                ->label('Keyword must be absent')
                                ->visible(fn (Get $get): bool => $get('check_type') !== Site::CHECK_TCP),
                        ]),

                        Textarea::make('request_headers')
                            ->label('Request headers')
                            ->rows(3)
                            ->placeholder("Authorization: Bearer token\nAccept: application/json")
                            ->helperText('Optional, one "Name: value" header per line. Stored encrypted with the app key.')
                            ->formatStateUsing(fn (mixed $state): string => is_array($state)
                                ? collect($state)->map(fn ($value, $name): string => "{$name}: {$value}")->implode("\n")
                                : (string) $state)
                            ->dehydrateStateUsing(function (?string $state): ?array {
                                $headers = [];

                                foreach (preg_split('/\r\n|\r|\n/', (string) $state) ?: [] as $line) {
                                    $parts = explode(':', $line, 2);

                                    if (count($parts) === 2 && trim($parts[0]) !== '') {
                                        $headers[trim($parts[0])] = trim($parts[1]);
                                    }
                                }

                                return $headers === [] ? null : $headers;
                            })
                            ->visible(fn (Get $get): bool => $get('check_type') !== Site::CHECK_TCP),

                        Textarea::make('request_body')
                            ->label('Request body')
                            ->rows(3)
                            ->helperText('Optional, sent with POST/PUT/PATCH requests.')
                            ->visible(fn (Get $get): bool => in_array($get('method'), ['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true) && $get('check_type') !== Site::CHECK_TCP),
                    ]),
            ]);
    }
}
