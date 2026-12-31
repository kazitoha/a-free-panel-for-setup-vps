<?php

namespace App\Filament\Resources\Incidents\Tables;

use App\Models\Incident;
use App\Services\Support\ActivityLogger;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class IncidentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('started_at', 'desc')
            ->poll('30s')
            ->columns([
                TextColumn::make('status')
                    ->state(fn (Incident $record): string => $record->isOpen() ? 'OPEN' : 'RESOLVED')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'OPEN' ? 'danger' : 'success'),

                TextColumn::make('severity')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'critical' => 'danger',
                        'warning' => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('title')
                    ->weight('bold')
                    ->searchable()
                    ->limit(55),

                TextColumn::make('site.name')
                    ->label('Site')
                    ->placeholder('server')
                    ->searchable(),

                TextColumn::make('type')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'site_down' => 'site down',
                        'site_ssl' => 'ssl',
                        'disk' => 'disk',
                        'service' => 'service',
                        'backup' => 'backup',
                        default => $state,
                    }),

                TextColumn::make('started_at')
                    ->label('Started')
                    ->since()
                    ->sortable(),

                TextColumn::make('resolved_at')
                    ->label('Resolved')
                    ->since()
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('notifications')
                    ->label('Alerts')
                    ->numeric()
                    ->alignCenter(),

                TextColumn::make('last_notified_at')
                    ->label('Last alert')
                    ->since()
                    ->placeholder('never')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'open' => 'Open',
                        'resolved' => 'Resolved',
                    ])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'open' => $query->whereNull('resolved_at'),
                        'resolved' => $query->whereNotNull('resolved_at'),
                        default => $query,
                    }),

                SelectFilter::make('severity')
                    ->options([
                        'critical' => 'Critical',
                        'warning' => 'Warning',
                        'info' => 'Info',
                    ]),

                SelectFilter::make('type')
                    ->options([
                        'site_down' => 'Site down',
                        'site_ssl' => 'SSL expiry',
                        'disk' => 'Disk',
                        'service' => 'Service',
                        'backup' => 'Backup',
                    ]),
            ])
            ->recordActions([
                Action::make('resolve')
                    ->label('Resolve')
                    ->icon('heroicon-m-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Incident $record): bool => $record->isOpen() && (auth()->user()?->isAdmin() ?? false))
                    ->action(function (Incident $record): void {
                        $record->update(['resolved_at' => now()]);

                        app(ActivityLogger::class)->log(
                            'incident.resolve',
                            'Resolved incident: '.$record->title,
                            ['type' => $record->type, 'severity' => $record->severity],
                            subject: $record,
                        );
                    }),
            ]);
    }
}
