<?php

namespace App\Filament\Resources\ActivityLogs\Tables;

use App\Models\ActivityLog;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class ActivityLogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->poll('60s')
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->since()
                    ->tooltip(fn (ActivityLog $record): string => (string) $record->created_at?->format('Y-m-d H:i:s'))
                    ->sortable(),

                TextColumn::make('event')
                    ->label('Action')
                    ->badge()
                    ->formatStateUsing(fn (string $state, ActivityLog $record): string => $record->label())
                    ->color(fn (ActivityLog $record): string => $record->color()),

                TextColumn::make('description')
                    ->searchable()
                    ->wrap()
                    ->limit(120),

                TextColumn::make('actor')
                    ->label('By')
                    ->searchable()
                    ->limit(40)
                    ->description(fn (ActivityLog $record): ?string => $record->ip_address),

                TextColumn::make('ip_address')
                    ->label('IP')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('subject_type')
                    ->label('Record')
                    ->formatStateUsing(fn (?string $state, ActivityLog $record): ?string => $state === null
                        ? null
                        : class_basename($state).($record->subject_id ? ' #'.$record->subject_id : ''))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('event')
                    ->label('Action')
                    ->options(fn (): array => ActivityLog::eventOptions())
                    ->multiple(),

                SelectFilter::make('actor')
                    ->label('User')
                    ->options(fn (): array => ActivityLog::query()
                        ->whereNotNull('actor')
                        ->distinct()
                        ->orderBy('actor')
                        ->limit(100)
                        ->pluck('actor', 'actor')
                        ->all()),

                Filter::make('date')
                    ->label('Date range')
                    ->schema([
                        DatePicker::make('from'),
                        DatePicker::make('until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date))),
            ])
            ->recordActions([
                Action::make('details')
                    ->label('Details')
                    ->icon('heroicon-m-eye')
                    ->modalHeading('Activity details')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (ActivityLog $record): HtmlString => new HtmlString(
                        '<div style="display:grid;gap:8px;font-size:13px;line-height:1.5">'
                        .'<div><strong>Action</strong><br>'.e($record->label()).'</div>'
                        .'<div><strong>Description</strong><br>'.e($record->description).'</div>'
                        .'<div><strong>User</strong><br>'.e($record->actor).'</div>'
                        .'<div><strong>IP address</strong><br>'.e($record->ip_address ?: '—').'</div>'
                        .'<div><strong>Time</strong><br>'.e((string) $record->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i:s T')).'</div>'
                        .'<div><strong>User agent</strong><br>'.e($record->user_agent ?: '—').'</div>'
                        .'<div><strong>Properties</strong><pre style="white-space:pre-wrap;word-break:break-word;font-size:12px;max-height:320px;overflow:auto">'
                        .e(json_encode($record->properties, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '—')
                        .'</pre></div>'
                        .'</div>'
                    )),
            ])
            ->paginated([25, 50, 100])
            ->emptyStateHeading('No activity recorded yet')
            ->emptyStateDescription('Panel actions, sign-ins and background jobs appear here as they happen.')
            ->emptyStateIcon('heroicon-o-clipboard-document-list');
    }
}
