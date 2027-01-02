<?php

namespace App\Filament\Widgets;

use App\Services\Security\SecurityAudit;
use Filament\Widgets\Widget;

class SecurityHealthScore extends Widget
{
    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() || auth()->user()?->isOperator();
    }

    protected static ?int $sort = 2;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '120s';

    protected string $view = 'filament.widgets.security-health-score';

    /**
     * @return array{score: int, grade: string, status: string, summary: string, checks: list<array<string, mixed>>}
     */
    public function report(): array
    {
        try {
            return app(SecurityAudit::class)->report();
        } catch (\Throwable $exception) {
            report($exception);

            return [
                'score' => 0,
                'grade' => 'F',
                'status' => 'critical',
                'summary' => 'The security audit could not be evaluated.',
                'checks' => [],
            ];
        }
    }
}
