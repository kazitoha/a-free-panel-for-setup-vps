<?php

namespace App\Filament\Resources\Sites\Tables;

use App\Models\Site;
use App\Models\SiteCheck;
use App\Services\Monitoring\UptimeHistory;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class SitesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->select('sites.*')
                ->addSelect([
                    'uptime_24h' => SiteCheck::query()
                        ->selectRaw('round(avg(is_up) * 100, 1)')
                        ->whereColumn('site_id', 'sites.id')
                        ->where('checked_at', '>=', now()->subDay()),
                ]))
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

                TextColumn::make('uptime_24h')
                    ->label('Uptime 24h')
                    ->suffix('%')
                    ->placeholder('—')
                    ->badge()
                    ->color(fn ($state): string => match (true) {
                        $state === null => 'gray',
                        (float) $state >= 99.5 => 'success',
                        (float) $state >= 95 => 'warning',
                        default => 'danger',
                    }),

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
                self::historyAction(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    private static function historyAction(): Action
    {
        return Action::make('uptime')
            ->label('Uptime')
            ->icon('heroicon-m-chart-bar')
            ->color('gray')
            ->modalHeading(fn (Site $record): string => 'Uptime · '.$record->name)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(function (Site $record): HtmlString {
                $history = app(UptimeHistory::class);
                $summary = $history->summary($record);
                $sparkline = $history->sparkline($record);

                $stat = fn (string $label, string $value): string => '<div style="padding:10px 12px;border:1px solid #e5e7eb;border-radius:10px">
                        <div style="font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:#6b7280">'.$label.'</div>
                        <div style="font-size:18px;font-weight:600">'.$value.'</div>
                    </div>';

                $uptime = fn (?float $value): string => $value === null ? '—' : number_format($value, 1).'%';

                $failures = $record->checks()
                    ->where('is_up', false)
                    ->latest('checked_at')
                    ->limit(5)
                    ->get()
                    ->map(fn (SiteCheck $check): string => '<li style="font-size:12px">'
                        .e((string) $check->checked_at?->timezone(config('app.timezone'))->format('Y-m-d H:i'))
                        .' · HTTP '.e((string) ($check->status_code ?? 'no response'))
                        .($check->error ? ' · '.e(Str::limit($check->error, 120)) : '')
                        .'</li>')
                    ->implode('');

                return new HtmlString(
                    '<div style="display:grid;gap:12px">'
                    .'<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:8px">'
                    .$stat('Uptime 24h', $uptime($summary['uptime_24h']))
                    .$stat('Uptime 7d', $uptime($summary['uptime_7d']))
                    .$stat('Avg response', $summary['avg_response_24h'] === null ? '—' : $summary['avg_response_24h'].' ms')
                    .$stat('Checks 24h', (string) $summary['checks_24h'])
                    .$stat('Failures 24h', (string) $summary['failures_24h'])
                    .$stat('Up/down flips', (string) $summary['transitions_24h'])
                    .'</div>'
                    .'<div>'.$sparkline.'</div>'
                    .($failures !== ''
                        ? '<div><p style="font-size:12px;font-weight:600;margin:0 0 4px">Recent failures</p><ul style="margin:0;padding-left:18px">'.$failures.'</ul></div>'
                        : '<p style="font-size:12px;color:#6b7280;margin:0">No failures recorded in the last 24 hours.</p>')
                    .'<p style="font-size:11px;color:#6b7280;margin:0">Samples are kept for '.config('panel.check_retention_days', 30).' days.</p>'
                    .'</div>'
                );
            });
    }
}
