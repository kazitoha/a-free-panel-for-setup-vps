<?php

namespace App\Filament\Resources\Sites\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class SiteForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('url')
                    ->url()
                    ->required(),
                TextInput::make('type')
                    ->required()
                    ->default('laravel'),
                TextInput::make('document_root'),
                TextInput::make('php_version'),
                TextInput::make('server')
                    ->required()
                    ->default('vps-1'),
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
                TextInput::make('sort_order')
                    ->numeric()
                    ->default(0),
                Textarea::make('notes')
                    ->columnSpanFull(),
            ]);
    }
}
