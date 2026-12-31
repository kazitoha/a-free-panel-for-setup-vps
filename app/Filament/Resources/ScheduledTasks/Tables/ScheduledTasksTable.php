<?php

namespace App\Filament\Resources\ScheduledTasks\Tables;

use App\Models\ScheduledTask;
use App\Services\Support\ActivityLogger;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class ScheduledTasksTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->weight('bold')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('command')
                    ->fontFamily('mono')
                    ->limit(45)
                    ->tooltip(fn (ScheduledTask $record): string => $record->command)
                    ->searchable(),

                TextColumn::make('cron_expression')
                    ->label('Cron')
                    ->badge()
                    ->color('gray')
                    ->fontFamily('mono'),

                TextColumn::make('timezone')
                    ->label('TZ')
                    ->toggleable(isToggledHiddenByDefault: true),

                ToggleColumn::make('is_active')
                    ->label('Enabled')
                    ->onColor('success')
                    ->offColor('danger')
                    ->authorize('update'),

                TextColumn::make('last_run_at')
                    ->label('Last run')
                    ->since()
                    ->placeholder('never')
                    ->sortable(),

                TextColumn::make('last_status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'success' => 'success',
                        'failed' => 'danger',
                        'running' => 'warning',
                        default => 'gray',
                    })
                    ->placeholder('—'),

                TextColumn::make('last_duration_ms')
                    ->label('Took')
                    ->suffix(' ms')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('run_count')
                    ->label('Runs')
                    ->numeric()
                    ->alignCenter(),
            ])
            ->recordActions([
                Action::make('runNow')
                    ->label('Run now')
                    ->icon('heroicon-m-play')
                    ->requiresConfirmation()
                    ->modalDescription('The scheduler runs this within a minute.')
                    ->visible(fn (): bool => auth()->user()?->isAdmin() ?? false)
                    ->action(function (ScheduledTask $record): void {
                        $record->update([
                            'requested_at' => now(),
                            'requested_by' => auth()->user()?->email,
                        ]);

                        app(ActivityLogger::class)->log(
                            'task.request',
                            'Queued scheduled task '.$record->name,
                            ['command' => $record->command],
                            subject: $record,
                        );

                        Notification::make()
                            ->title('Task queued')
                            ->body('It runs on the next scheduler tick (within a minute).')
                            ->success()
                            ->send();
                    }),

                Action::make('output')
                    ->label('Output')
                    ->icon('heroicon-m-command-line')
                    ->modalHeading(fn (ScheduledTask $record): string => 'Output · '.$record->name)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (ScheduledTask $record): HtmlString => new HtmlString(
                        '<pre style="white-space: pre-wrap; word-break: break-word; font-size: 12px; max-height: 420px; overflow: auto;">'
                        .e($record->last_output ?: 'No output recorded yet.')
                        .'</pre>'
                    )),

                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
