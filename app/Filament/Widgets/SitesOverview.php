<?php

namespace App\Filament\Widgets;

use App\Models\Site;
use App\Models\SiteCheck;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;

class SitesOverview extends TableWidget
{
    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() || auth()->user()?->isOperator();
    }

    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '60s';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Site::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->select('sites.*')
                ->addSelect([
                    'uptime_24h' => SiteCheck::query()
                        ->selectRaw('round(avg(is_up) * 100, 1)')
                        ->whereColumn('site_id', 'sites.id')
                        ->where('checked_at', '>=', now()->subDay()),
                ]))
            ->heading('Active sites')
            ->description('Live status, HTTP codes, response time and certificate expiry for monitored sites.')
            ->columns([
                TextColumn::make('name')
                    ->weight('bold')
                    ->searchable(),

                TextColumn::make('url')
                    ->url(fn (Site $record): string => $record->url, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->limit(42),

                TextColumn::make('type')
                    ->badge()
                    ->color('gray'),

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

                TextColumn::make('last_status_code')
                    ->label('HTTP')
                    ->placeholder('-'),

                TextColumn::make('last_response_ms')
                    ->label('Response')
                    ->suffix(' ms')
                    ->placeholder('-'),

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

                TextColumn::make('last_checked_at')
                    ->label('Checked')
                    ->since()
                    ->placeholder('never'),
            ])
            ->headerActions([
                Action::make('checkNow')
                    ->label('Check now')
                    ->icon('heroicon-m-arrow-path')
                    ->action(function (): void {
                        Artisan::call('sites:check');
                    }),
            ])
            ->paginated(false);
    }
}
