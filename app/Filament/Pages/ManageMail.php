<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Models\ComponentInstall;
use App\Services\Mail\MailuClient;
use App\Services\Operations\ServerSetup;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;
use UnitEnum;

class ManageMail extends Page
{
    use InteractsWithPanelTabs;

    private const TABS = ['overview', 'mailboxes', 'aliases', 'queue'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|UnitEnum|null $navigationGroup = 'Sites';

    protected static ?string $navigationLabel = 'Mail';

    protected static ?string $title = 'Mail';

    protected static ?string $slug = 'mail';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.manage-mail';

    public ?string $domain = null;

    public string $newDomain = '';

    public string $mailHostname = '';

    public string $mailDomain = '';

    /**
     * @var array{local: string, name: string, password: string, quota_mb: int|string}
     */
    public array $newUser = ['local' => '', 'name' => '', 'password' => '', 'quota_mb' => 1024];

    /**
     * @var array{local: string, destinations: string}
     */
    public array $newAlias = ['local' => '', 'destinations' => ''];

    public ?string $error = null;

    /**
     * @var array{label: string, email: string, password: string}|null
     */
    public ?array $credentials = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    private ?array $domainsCache = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(MailuClient $mailu, ServerSetup $setup): void
    {
        $this->initializePanelTab('overview');
        $this->mailHostname = $setup->defaultMailHostname();
        $this->mailDomain = $this->defaultMailDomain($this->mailHostname);

        if (! $mailu->configured()) {
            return;
        }

        $domains = $this->domains();

        if ($this->domain === null && $domains !== []) {
            $this->domain = (string) ($domains[0]['name'] ?? '') ?: null;
        }
    }

    public function configured(): bool
    {
        return app(MailuClient::class)->configured();
    }

    public function pendingMailuInstall(): ?ComponentInstall
    {
        return ComponentInstall::query()
            ->where('component', 'mailu')
            ->whereIn('status', [ComponentInstall::STATUS_REQUESTED, ComponentInstall::STATUS_RUNNING])
            ->latest('id')
            ->first();
    }

    public function installMailu(ServerSetup $setup): void
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);

        $this->validate([
            'mailHostname' => ['required', 'string', 'max:253'],
            'mailDomain' => ['nullable', 'string', 'max:253'],
        ]);

        if (! $setup->agentAvailable()) {
            Notification::make()
                ->title('Component installer helper is missing')
                ->body('Run sudo panel-deploy (or deploy/install.sh) once on the server to restore /usr/local/bin/panel-setup and /usr/local/lib/panel/panel-install.sh, then try again.')
                ->danger()
                ->send();

            return;
        }

        try {
            $setup->request('mailu', (string) (auth()->user()?->email ?? 'panel'), [
                'mail_hostname' => $this->mailHostname,
                'mail_domain' => $this->mailDomain,
            ]);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not queue Mailu')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Mailu install queued')
            ->body('Point the mail hostname, MX and SPF/DKIM/DMARC records at this server. The scheduler starts the install within a minute.')
            ->success()
            ->send();
    }

    public function webUrl(): string
    {
        return app(MailuClient::class)->webUrl();
    }

    public function updatedDomain(): void
    {
        $this->error = null;
        $this->credentials = null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function domains(): array
    {
        if ($this->domainsCache !== null) {
            return $this->domainsCache;
        }

        try {
            return $this->domainsCache = app(MailuClient::class)->domains();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();

            return $this->domainsCache = [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function selectedDomain(): array
    {
        if ($this->domain === null || trim($this->domain) === '') {
            return [];
        }

        try {
            return app(MailuClient::class)->domain($this->domain);
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();

            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function users(): array
    {
        if ($this->domain === null) {
            return [];
        }

        try {
            return app(MailuClient::class)->users($this->domain);
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();

            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function aliases(): array
    {
        if ($this->domain === null) {
            return [];
        }

        try {
            return app(MailuClient::class)->aliases($this->domain);
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();

            return [];
        }
    }

    /**
     * @return array{available: ?bool, output: string, error: ?string, at: ?string}
     */
    public function queue(): array
    {
        $cached = Cache::get('mail.queue');

        if (! is_array($cached)) {
            return ['available' => null, 'output' => '', 'error' => null, 'at' => null];
        }

        return [
            'available' => (bool) ($cached['available'] ?? false),
            'output' => (string) ($cached['output'] ?? ''),
            'error' => is_string($cached['error'] ?? null) ? $cached['error'] : null,
            'at' => is_string($cached['at'] ?? null) ? $cached['at'] : null,
        ];
    }

    public function humanBytes(int|float|null $bytes): string
    {
        $bytes = (float) ($bytes ?? 0);
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;

        while ($bytes >= 1024 && $index < count($units) - 1) {
            $bytes /= 1024;
            $index++;
        }

        return $index === 0 ? number_format($bytes).' B' : number_format($bytes, 1).' '.$units[$index];
    }

    public function createDomain(MailuClient $mailu): void
    {
        try {
            $name = $mailu->validateDomain($this->newDomain);
            $mailu->createDomain($name);

            app(ActivityLogger::class)->log('mail.domain.create', "Created Mailu domain {$name}", ['domain' => $name]);

            $this->domainsCache = null;
            $this->domain = $name;
            $this->newDomain = '';

            Notification::make()->title("Mail domain {$name} created")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not create the mail domain')->body($exception->getMessage())->danger()->send();
        }
    }

    public function createUser(MailuClient $mailu): void
    {
        try {
            $domain = $this->requireDomain($mailu);
            $local = $this->validateLocalPart((string) ($this->newUser['local'] ?? ''));
            $email = $local.'@'.$domain;

            $password = trim((string) ($this->newUser['password'] ?? ''));

            if ($password === '') {
                $password = Str::password(16, symbols: false);
            }

            $quotaMb = max(0, (int) ($this->newUser['quota_mb'] ?? 0));
            $name = trim((string) ($this->newUser['name'] ?? ''));

            $mailu->createUser($email, $password, $quotaMb * 1024 * 1024, $name);

            app(ActivityLogger::class)->log(
                'mail.user.create',
                "Created mailbox {$email}",
                ['email' => $email, 'domain' => $domain, 'quota_mb' => $quotaMb],
            );

            $this->credentials = [
                'label' => 'Mailbox created — copy the password now',
                'email' => $email,
                'password' => $password,
            ];
            $this->newUser = ['local' => '', 'name' => '', 'password' => '', 'quota_mb' => 1024];
            $this->resetValidation();

            Notification::make()->title("Mailbox {$email} created")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not create the mailbox')->body($exception->getMessage())->danger()->send();
        }
    }

    public function resetUserPassword(string $email, MailuClient $mailu): void
    {
        try {
            $password = Str::password(16, symbols: false);
            $mailu->updateUserPassword($email, $password);

            app(ActivityLogger::class)->log('mail.user.password', "Reset the password for {$email}", ['email' => $email]);

            $this->credentials = [
                'label' => 'Password reset — copy it now',
                'email' => strtolower($email),
                'password' => $password,
            ];

            Notification::make()->title("Password reset for {$email}")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not reset the password')->body($exception->getMessage())->danger()->send();
        }
    }

    public function deleteUser(string $email, MailuClient $mailu): void
    {
        try {
            $mailu->deleteUser($email);

            app(ActivityLogger::class)->log('mail.user.delete', "Deleted mailbox {$email}", ['email' => $email]);

            Notification::make()->title("Mailbox {$email} deleted")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not delete the mailbox')->body($exception->getMessage())->danger()->send();
        }
    }

    public function createAlias(MailuClient $mailu): void
    {
        try {
            $domain = $this->requireDomain($mailu);
            $local = $this->validateLocalPart((string) ($this->newAlias['local'] ?? ''));
            $email = $local.'@'.$domain;

            $destinations = collect(preg_split('/[\s,;]+/', (string) ($this->newAlias['destinations'] ?? '')) ?: [])
                ->map(fn (string $address): string => trim($address))
                ->filter()
                ->values()
                ->all();

            $mailu->createAlias($email, $destinations);

            app(ActivityLogger::class)->log(
                'mail.alias.create',
                "Created alias {$email}",
                ['email' => $email, 'destinations' => $destinations],
            );

            $this->newAlias = ['local' => '', 'destinations' => ''];
            $this->resetValidation();

            Notification::make()->title("Alias {$email} created")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not create the alias')->body($exception->getMessage())->danger()->send();
        }
    }

    public function deleteAlias(string $email, MailuClient $mailu): void
    {
        try {
            $mailu->deleteAlias($email);

            app(ActivityLogger::class)->log('mail.alias.delete', "Deleted alias {$email}", ['email' => $email]);

            Notification::make()->title("Alias {$email} deleted")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not delete the alias')->body($exception->getMessage())->danger()->send();
        }
    }

    private function requireDomain(MailuClient $mailu): string
    {
        if ($this->domain === null || trim($this->domain) === '') {
            throw new \RuntimeException('Choose a mail domain first.');
        }

        return $mailu->validateDomain($this->domain);
    }

    private function validateLocalPart(string $local): string
    {
        $local = strtolower(trim($local));

        if (preg_match('/^[a-z0-9]([a-z0-9._%+-]{0,63})$/i', $local) !== 1) {
            throw new \RuntimeException('Enter a valid mailbox name before @ (letters, numbers, . _ % + -).');
        }

        return $local;
    }

    private function defaultMailDomain(string $hostname): string
    {
        $host = strtolower(trim($hostname));

        if (str_starts_with($host, 'mail.')) {
            return substr($host, 5);
        }

        return $host;
    }
}
