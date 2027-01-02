<?php

namespace App\Filament\Resources\Domains\Tables;

use App\Filament\Resources\Domains\DomainResource;
use App\Models\Domain;
use App\Services\Domains\DomainMetrics;
use App\Services\Operations\ServiceActionRunner;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class DomainsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->heading('Websites & DNS')
            ->description(fn (): string => sprintf(
                '%d domains · %d active · DNS is managed by PowerDNS or Cloudflare',
                Domain::query()->count(),
                Domain::query()->where('is_active', true)->count(),
            ))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('deploys'))
            ->defaultPaginationPageOption(20)
            ->paginationPageOptions([10, 20, 50])
            ->emptyStateHeading('No domains yet')
            ->emptyStateDescription('Add a domain or sync the existing PowerDNS zones.')
            ->columns([
                TextColumn::make('domain')
                    ->label('Domain')
                    ->weight('semibold')
                    ->searchable()
                    ->sortable()
                    ->url(fn (Domain $record): string => 'https://'.$record->domain, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->description(function (Domain $record): string {
                        $parts = [Domain::types()[$record->type] ?? $record->type];

                        if ($record->usesPhp() && filled($record->php_version)) {
                            $parts[] = 'PHP '.$record->php_version;
                        }

                        if ($record->isProxy() && filled($record->proxy_target)) {
                            $parts[] = (string) $record->proxy_target;
                        }

                        if ($record->runtimeHasFailures()) {
                            $parts[] = 'runtime failed';
                        }

                        if ($record->deploy_status === 'failed') {
                            $parts[] = 'deploy failed';
                        }

                        return implode(' · ', $parts);
                    }),

                TextColumn::make('document_root')
                    ->label('Document root')
                    ->state(fn (Domain $record): string => $record->isProxy() ? (string) $record->proxy_target : (string) $record->document_root)
                    ->placeholder('—')
                    ->limit(42)
                    ->tooltip(fn (Domain $record): string => $record->isProxy() ? (string) $record->proxy_target : (string) $record->document_root)
                    ->searchable(),

                TextColumn::make('dns_zone')
                    ->label('DNS zone')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),

                ToggleColumn::make('is_active')
                    ->label('Active')
                    ->onColor('success')
                    ->offColor('gray')
                    ->authorize('update')
                    ->afterStateUpdated(fn () => DomainResource::queueSync()),

                TextColumn::make('database_name')
                    ->label('Database')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('runtime')
                    ->label('Runtime')
                    ->state(function (Domain $record): ?string {
                        $parts = [];

                        if ($record->scheduler_enabled) {
                            $status = $record->runtimeStatus('scheduler')['status'];
                            $parts[] = 'Scheduler'.($status === 'failed' ? ' (failed)' : ($status === 'success' ? ' (ok)' : ''));
                        }

                        if ($record->queue_worker_enabled) {
                            $status = $record->runtimeStatus('worker')['status'];
                            $parts[] = 'Worker'.($status === 'failed' ? ' (failed)' : ($status === 'success' ? ' (ok)' : ''));
                        }

                        return $parts === [] ? null : implode(' · ', $parts);
                    })
                    ->color(fn (Domain $record): string => $record->runtimeHasFailures() ? 'danger' : 'success')
                    ->placeholder('Off')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('deploy_status')
                    ->label('Deploy')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        'queued', 'running', 'rolled_back' => 'warning',
                        'success' => 'success',
                        'failed' => 'danger',
                        default => 'gray',
                    })
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('usage')
                    ->label('Disk / traffic')
                    ->state(function (Domain $record): string {
                        $metrics = app(DomainMetrics::class);
                        $disk = $metrics->humanBytes($record->disk_used_bytes);
                        $traffic = $metrics->humanBytes($record->traffic_used_bytes);

                        return 'Disk '.$disk.($record->disk_quota_mb ? ' / '.$record->disk_quota_mb.' MB' : '')
                            .' · Traffic '.$traffic.($record->traffic_quota_mb ? ' / '.$record->traffic_quota_mb.' MB' : '');
                    })
                    ->color(fn (Domain $record): string => app(DomainMetrics::class)->isOverQuota($record) ? 'danger' : 'gray')
                    ->toggleable(),

                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('ssl')
                    ->label('SSL')
                    ->icon(Heroicon::OutlinedLockClosed)
                    ->color('gray')
                    ->authorize('update')
                    ->modalHeading(fn (Domain $record): string => 'SSL certificate · '.$record->domain)
                    ->modalWidth('3xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (Domain $record): View => view('filament.domain-ssl-modal', ['domain' => $record])),

                Action::make('backups')
                    ->label('Site backups')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('gray')
                    ->authorize('update')
                    ->modalHeading(fn (Domain $record): string => 'Site backups · '.$record->domain)
                    ->modalWidth('5xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (Domain $record): View => view('filament.domain-backup-modal', ['domain' => $record])),

                Action::make('dns')
                    ->label('DNS')
                    ->icon(Heroicon::OutlinedGlobeAlt)
                    ->color('primary')
                    ->authorize('update')
                    ->modalHeading(fn (Domain $record): string => 'DNS · '.$record->domain)
                    ->modalWidth('6xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (Domain $record): View => view('filament.domain-dns-modal', ['domain' => $record])),

                EditAction::make()
                    ->iconButton()
                    ->tooltip('Edit domain'),

                ActionGroup::make([
                    Action::make('deploy')
                        ->label('Deploy now')
                        ->icon('heroicon-m-play')
                        ->color('primary')
                        ->authorize('update')
                        ->visible(fn (Domain $record): bool => filled($record->deploy_command))
                        ->requiresConfirmation()
                        ->modalHeading(fn (Domain $record): string => "Deploy {$record->domain}?")
                        ->modalDescription('The scheduler runs the deploy command as www-data inside the application root within a minute.')
                        ->action(fn (Domain $record) => DomainResource::queueDeploy($record)),

                    Action::make('rollbackDeploy')
                        ->label('Rollback deploy...')
                        ->icon('heroicon-m-arrow-uturn-left')
                        ->color('warning')
                        ->authorize('update')
                        ->visible(fn (Domain $record): bool => $record->deploys()->whereNotNull('previous_ref')->exists()
                            || filled($record->rollback_command))
                        ->modalHeading(fn (Domain $record): string => "Rollback {$record->domain}")
                        ->modalDescription('Pick a deploy from history. The panel restores the commit or release that was live before that deploy, then restarts Laravel queues.')
                        ->schema(fn (Domain $record): array => [
                            Select::make('deploy_id')
                                ->label('Deploy history entry')
                                ->required()
                                ->options(fn (): array => $record->deploys()
                                    ->latest('id')
                                    ->limit(15)
                                    ->get()
                                    ->mapWithKeys(fn ($deploy): array => [
                                        $deploy->getKey() => sprintf(
                                            '#%d · %s · %s · %s%s',
                                            $deploy->getKey(),
                                            strtoupper((string) $deploy->status),
                                            $deploy->started_at?->format('Y-m-d H:i') ?? '—',
                                            $deploy->release_ref ? substr((string) $deploy->release_ref, 0, 10) : 'no ref',
                                            $deploy->requested_by ? ' · '.$deploy->requested_by : '',
                                        ),
                                    ])
                                    ->all()),
                        ])
                        ->action(function (Domain $record, array $data): void {
                            $deploy = $record->deploys()->find($data['deploy_id'] ?? 0);

                            if ($deploy === null) {
                                Notification::make()->title('Deploy entry not found')->danger()->send();

                                return;
                            }

                            DomainResource::queueRollback($record, $deploy);
                        }),

                    Action::make('deployLog')
                        ->label('Deploy history')
                        ->icon('heroicon-m-command-line')
                        ->color('gray')
                        ->authorize('update')
                        ->visible(fn (Domain $record): bool => filled($record->deploy_output) || in_array($record->deploy_status, ['queued', 'running'], true) || ($record->deploys_count ?? 0) > 0)
                        ->modalHeading(fn (Domain $record): string => 'Deploy history · '.$record->domain)
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Close')
                        ->modalContent(function (Domain $record): HtmlString {
                            $history = $record->deploys()->latest('id')->limit(10)->get();

                            if ($history->isEmpty()) {
                                return new HtmlString(
                                    '<p style="margin-bottom:8px;font-size:12px;color:#666;">Status: '
                                    .e((string) ($record->deploy_status ?? 'never')).' · Exit code: '
                                    .e((string) ($record->deploy_exit_code ?? '-')).'</p>'
                                    .'<pre style="white-space: pre-wrap; word-break: break-word; font-size: 12px; max-height: 420px; overflow: auto;">'
                                    .e($record->deploy_output ?: 'No output recorded yet.')
                                    .'</pre>'
                                );
                            }

                            $html = '';

                            foreach ($history as $deploy) {
                                $color = match ($deploy->status) {
                                    'success' => '#16a34a',
                                    'failed' => '#dc2626',
                                    default => '#d97706',
                                };

                                $meta = '<strong style="color:'.$color.'">'.e(strtoupper((string) $deploy->status)).'</strong>'
                                    .' · '.e($deploy->started_at?->format('Y-m-d H:i:s') ?? '')
                                    .' · exit '.e((string) ($deploy->exit_code ?? '-'))
                                    .' · '.e(number_format(($deploy->duration_ms ?? 0) / 1000, 1)).'s'
                                    .' · by '.e((string) ($deploy->requested_by ?? '—'));

                                if ($deploy->is_rollback) {
                                    $meta .= ' · <strong>ROLLBACK</strong>'.($deploy->rollback_of_id ? ' of #'.(int) $deploy->rollback_of_id : '');
                                }

                                if ($deploy->release_ref) {
                                    $meta .= ' · ref '.e(substr((string) $deploy->release_ref, 0, 10));
                                }

                                if ($deploy->previous_ref) {
                                    $meta .= ' · prev '.e(substr((string) $deploy->previous_ref, 0, 10));
                                }

                                if ($deploy->health_status) {
                                    $meta .= ' · health '.e((string) $deploy->health_status);
                                }

                                $html .= '<div style="margin-bottom:16px;border-bottom:1px solid #e5e7eb;padding-bottom:12px">'
                                    .'<p style="margin:0 0 6px;font-size:12px;color:#374151">'.$meta.'</p>'
                                    .($deploy->health_message ? '<p style="margin:0 0 6px;font-size:12px;color:#6b7280">'.e((string) $deploy->health_message).'</p>' : '')
                                    .'<pre style="white-space: pre-wrap; word-break: break-word; font-size: 12px; max-height: 240px; overflow: auto; margin:0;">'
                                    .e($deploy->output ?: 'No output recorded.')
                                    .'</pre>'
                                    .'</div>';
                            }

                            return new HtmlString($html);
                        }),

                    Action::make('reloadTls')
                        ->label('Reload Caddy / TLS')
                        ->icon('heroicon-m-arrow-path-rounded-square')
                        ->color('gray')
                        ->authorize('update')
                        ->requiresConfirmation()
                        ->modalHeading(fn (Domain $record): string => "Reload Caddy for {$record->domain}?")
                        ->modalDescription('Caddy auto-renews certificates before expiry. Reloading applies any queued config and reloads TLS certificates; it does not delete or re-issue a valid certificate.')
                        ->action(function (Domain $record): void {
                            try {
                                app(ServiceActionRunner::class)->request(
                                    'caddy',
                                    'reload',
                                    (string) (auth()->user()?->email ?? 'panel'),
                                );

                                Notification::make()
                                    ->title('Caddy reload queued')
                                    ->body('The scheduler reloads Caddy within a minute.')
                                    ->success()
                                    ->send();
                            } catch (\Throwable $exception) {
                                Notification::make()
                                    ->title('Could not queue the reload')
                                    ->body($exception->getMessage())
                                    ->danger()
                                    ->send();
                            }
                        }),

                    Action::make('webhook')
                        ->label('Deploy webhook')
                        ->icon('heroicon-m-bolt')
                        ->color('gray')
                        ->authorize('update')
                        ->modalHeading(fn (Domain $record): string => 'Deploy webhook · '.$record->domain)
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Close')
                        ->modalContent(fn (Domain $record): View => view('filament.domain-webhook-modal', [
                            'domain' => $record,
                            'url' => route('api.deploy.webhook', [
                                'domain' => $record->domain,
                                'token' => $record->ensureWebhookToken(),
                            ]),
                        ])),

                    Action::make('sync')
                        ->label('Apply Caddy config')
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->color('gray')
                        ->authorize('update')
                        ->action(fn () => DomainResource::queueSync()),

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
                ])
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->iconButton()
                    ->tooltip('More actions')
                    ->color('gray'),
            ]);
    }
}
