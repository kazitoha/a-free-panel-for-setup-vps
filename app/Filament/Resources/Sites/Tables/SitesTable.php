<?php

namespace App\Filament\Resources\Sites\Tables;

use App\Models\Site;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

class SitesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->weight('bold')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('url')
                    ->url(fn (Site $record): string => $record->url, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->searchable()
                    ->limit(42),

                TextColumn::make('type')
                    ->badge()
                    ->color('gray')
                    ->sortable(),

                TextColumn::make('php_version')
                    ->label('PHP')
                    ->placeholder('-'),

                TextColumn::make('status')
                    ->state(fn (Site $record): string => $record->last_status_code === null
                        ? 'unknown'
                        : ($record->isUp() ? 'UP' : 'DOWN'))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'UP' => 'success',
                        'DOWN' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('last_response_ms')
                    ->label('Response')
                    ->suffix(' ms')
                    ->placeholder('-')
                    ->sortable(),

                TextColumn::make('ssl_expires_at')
                    ->label('SSL')
                    ->state(fn (Site $record): ?string => $record->sslDaysLeft() === null
                        ? null
                        : $record->sslDaysLeft().' d')
                    ->badge()
                    ->color(fn (Site $record): string => match (true) {
                        $record->sslDaysLeft() === null => 'gray',
                        $record->sslDaysLeft() <= 7 => 'danger',
                        $record->sslDaysLeft() <= 21 => 'warning',
                        default => 'success',
                    }),

                ToggleColumn::make('is_active')
                    ->label('Active')
                    ->onColor('success')
                    ->offColor('danger')
                    ->authorize('update')
                    ->tooltip(fn (Site $record): string => $record->is_active
                        ? 'Monitoring on — click to pause'
                        : 'Monitoring paused — click to resume'),

                ToggleColumn::make('notifications_enabled')
                    ->label('Notify')
                    ->onColor('success')
                    ->offColor('gray')
                    ->authorize('update')
                    ->tooltip(fn (Site $record): string => $record->notifications_enabled
                        ? 'Alerts on — click to mute this site'
                        : 'Alerts muted — click to re-enable'),

                TextColumn::make('last_checked_at')
                    ->label('Checked')
                    ->since()
                    ->placeholder('never')
                    ->sortable(),

                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
