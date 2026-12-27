<?php

namespace App\Filament\Resources\Domains\Schemas;

use App\Filament\Resources\Domains\DomainResource;
use App\Models\Domain;
use App\Services\PackageUpdates;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class DomainForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('domain')
                    ->label('Domain')
                    ->required()
                    ->maxLength(253)
                    ->regex('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/')
                    ->unique(ignoreRecord: true)
                    ->placeholder('example.com')
                    ->helperText('Lowercase hostname only, no https://. Point its DNS A record at this server before saving so Caddy can issue the certificate.'),

                Select::make('type')
                    ->label('Site type')
                    ->options(Domain::types())
                    ->required()
                    ->default(Domain::TYPE_LARAVEL)
                    ->live(),

                TextInput::make('document_root')
                    ->label('Document root')
                    ->placeholder('/var/www/example.com/public')
                    ->helperText('Absolute path under '.implode(', ', (array) config('panel.domain_roots', ['/var/www'])).'. For Laravel, point it at the public/ directory.')
                    ->visible(fn (Get $get): bool => $get('type') !== Domain::TYPE_PROXY)
                    ->required(fn (Get $get): bool => $get('type') !== Domain::TYPE_PROXY)
                    ->rules([
                        fn (Get $get): array => $get('type') === Domain::TYPE_PROXY ? [] : [
                            function (string $attribute, mixed $value, Closure $fail): void {
                                if (! Domain::isValidDocumentRoot(is_string($value) ? $value : null)) {
                                    $fail('The document root must be an absolute path under '.implode(', ', (array) config('panel.domain_roots', ['/var/www'])).'.');
                                }
                            },
                        ],
                    ]),

                Select::make('php_version')
                    ->label('PHP version')
                    ->options(fn (): array => collect(DomainResource::phpVersionOptions())
                        ->mapWithKeys(fn (string $version): array => [$version => "PHP {$version}"])
                        ->all())
                    ->default(fn (): ?string => app(PackageUpdates::class)->currentPhpSeries())
                    ->visible(fn (Get $get): bool => in_array($get('type'), [Domain::TYPE_LARAVEL, Domain::TYPE_PHP], true))
                    ->required(fn (Get $get): bool => in_array($get('type'), [Domain::TYPE_LARAVEL, Domain::TYPE_PHP], true))
                    ->in(fn (): array => DomainResource::phpVersionOptions()),

                TextInput::make('proxy_target')
                    ->label('Proxy target')
                    ->placeholder('http://127.0.0.1:3000')
                    ->helperText('The upstream URL Caddy forwards requests to.')
                    ->visible(fn (Get $get): bool => $get('type') === Domain::TYPE_PROXY)
                    ->required(fn (Get $get): bool => $get('type') === Domain::TYPE_PROXY)
                    ->rules([
                        fn (Get $get): array => $get('type') === Domain::TYPE_PROXY ? [
                            'string',
                            'max:255',
                            'regex:~^https?://[^\s{}"\'#;]+$~',
                        ] : [],
                    ]),

                Toggle::make('is_active')
                    ->label('Active in Caddy config')
                    ->helperText('When off, the domain block is removed from the generated Caddy config on the next apply.')
                    ->default(true)
                    ->required(),

                Toggle::make('provision_document_root')
                    ->label('Create document root')
                    ->helperText('Create the directory (and a starter index file) if it does not exist yet.')
                    ->visible(fn (Get $get): bool => $get('type') !== Domain::TYPE_PROXY)
                    ->default(false),

                Toggle::make('provision_dns')
                    ->label('Create DNS zone')
                    ->helperText('Create a PowerDNS zone with default A records when DNS management is configured.')
                    ->default(false),

                Toggle::make('provision_database')
                    ->label('Create database & user')
                    ->helperText('Create a MySQL database and user with ALL privileges (password is shown once).')
                    ->default(false),

                Textarea::make('notes')
                    ->columnSpanFull(),
            ]);
    }
}
