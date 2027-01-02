<?php

namespace App\Filament\Pages;

use App\Services\Monitoring\DnsPropagationChecker;
use App\Services\Monitoring\NetworkDiagnostics;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Throwable;
use UnitEnum;

class Diagnostics extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static string|UnitEnum|null $navigationGroup = 'Monitoring';

    protected static ?string $navigationLabel = 'Diagnostics';

    protected static ?string $title = 'Diagnostics';

    protected static ?string $slug = 'diagnostics';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.diagnostics';

    public string $dnsDomain = '';

    public string $dnsType = 'A';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $dnsResult = null;

    public string $blacklistTarget = '';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $blacklistResult = null;

    public string $portHost = '';

    public int $portNumber = 443;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $portResult = null;

    public string $mailProtocol = 'smtp';

    public string $mailHost = '';

    public int $mailPort = 25;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $mailResult = null;

    public ?string $error = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function checkDns(DnsPropagationChecker $checker): void
    {
        $this->error = null;
        $this->dnsResult = null;

        try {
            $this->dnsResult = $checker->check($this->dnsDomain, $this->dnsType);
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('DNS check failed')->body($exception->getMessage())->danger()->send();
        }
    }

    public function checkBlacklist(NetworkDiagnostics $diagnostics): void
    {
        $this->error = null;
        $this->blacklistResult = null;

        try {
            $this->blacklistResult = $diagnostics->blacklist($this->blacklistTarget);
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Blacklist check failed')->body($exception->getMessage())->danger()->send();
        }
    }

    public function checkPort(NetworkDiagnostics $diagnostics): void
    {
        $this->error = null;
        $this->portResult = null;

        try {
            $this->portResult = $diagnostics->port($this->portHost, $this->portNumber);
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Port check failed')->body($exception->getMessage())->danger()->send();
        }
    }

    public function checkMail(NetworkDiagnostics $diagnostics): void
    {
        $this->error = null;
        $this->mailResult = null;

        try {
            $this->mailResult = $diagnostics->mailBanner($this->mailProtocol, $this->mailHost, $this->mailPort);
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Mail test failed')->body($exception->getMessage())->danger()->send();
        }
    }
}
