<?php

namespace App\Filament\Resources\Domains\Tables;

use App\Filament\Pages\ManageDns;
use App\Filament\Resources\Domains\DomainResource;
use App\Models\Domain;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

class DomainsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('domain')
                    ->weight('bold')
                    ->searchable()
                    ->sortable()
                    ->url(fn (Domain $record): string => 'https://'.$record->domain, shouldOpenInNewTab: true)
                    ->color('primary'),

                TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Domain::types()[$state] ?? $state)
                    ->color('gray'),

                TextColumn::make('document_root')
                    ->label('Document root')
                    ->state(fn (Domain $record): string => $record->isProxy() ? (string) $record->proxy_target : (string) $record->document_root)
                    ->limit(42)
                    ->searchable(),

                TextColumn::make('php_version')
                    ->label('PHP')
                    ->placeholder('-'),

                TextColumn::make('dns_zone')
                    ->label('DNS zone')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('database_name')
                    ->label('Database')
                    ->placeholder('—')
                    ->toggleable(),

                ToggleColumn::make('is_active')
                    ->label('Active')
                    ->onColor('success')
                    ->offColor('danger')
                    ->authorize('update')
                    ->afterStateUpdated(fn () => DomainResource::queueSync()),

                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->since()
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('dns')
                    ->label('DNS')
                    ->icon(Heroicon::OutlinedGlobeAlt)
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Open this domain in DNS zones')
                    ->authorize('update')
                    ->url(fn (Domain $record): string => ManageDns::getUrl(['zone' => $record->domain])),
                Action::make('sync')
                    ->label('Apply config')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Queue the Caddy config for this domain list again')
                    ->authorize('update')
                    ->action(fn () => DomainResource::queueSync()),
                EditAction::make(),
                Action::make('delete')
                    ->label('Delete')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (Domain $record): string => "Delete {$record->domain}?")
                    ->modalDescription('The domain block is removed from the generated Caddy config on the next apply. Files on disk are not touched.')
                    ->authorize('delete')
                    ->action(function (Domain $record): void {
                        $record->delete();
                        DomainResource::queueSync();
                    }),
            ]);
    }
}
