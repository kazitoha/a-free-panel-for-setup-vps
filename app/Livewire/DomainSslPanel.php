<?php

namespace App\Livewire;

use App\Models\Domain;
use App\Services\Domains\DomainManager;
use App\Services\Hosting\CaddyAgent;
use App\Services\Hosting\CaddyConfig;
use App\Services\Hosting\SslInspector;
use App\Services\Support\ActivityLogger;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use RuntimeException;
use Throwable;

class DomainSslPanel extends Component
{
    public Domain $domain;

    public string $certPem = '';

    public string $keyPem = '';

    public ?string $error = null;

    public ?string $message = null;

    public function mount(Domain $domain): void
    {
        $this->authorizeAdmin();
        $this->domain = $domain;
    }

    /**
     * @return array{reachable: bool, error: ?string, cert: ?array<string, mixed>}
     */
    public function inspection(): array
    {
        try {
            return app(SslInspector::class)->inspectDomain((string) $this->domain->domain);
        } catch (Throwable $exception) {
            return ['reachable' => false, 'error' => $exception->getMessage(), 'cert' => null];
        }
    }

    public function helperAvailable(): bool
    {
        return app(CaddyAgent::class)->available();
    }

    public function reissue(CaddyAgent $agent): void
    {
        $this->authorizeAdmin();
        $this->error = null;
        $this->message = null;

        if ($this->domain->usesCustomSsl()) {
            $this->error = 'Switch this domain to automatic Caddy certificates before requesting a reissue.';

            return;
        }

        try {
            $agent->reissueCertificate((string) $this->domain->domain);

            app(ActivityLogger::class)->log(
                'domain.ssl.reissue',
                "Requested a fresh certificate for {$this->domain->domain}",
                ['domain' => $this->domain->domain],
                subject: $this->domain,
            );

            $this->message = 'Caddy was reloaded. The certificate is reissued on the next TLS handshake.';
            Notification::make()->title('Certificate reissue requested')->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not reissue the certificate')->body($exception->getMessage())->danger()->send();
        }
    }

    public function installCustom(CaddyAgent $agent, CaddyConfig $config, SslInspector $inspector, DomainManager $manager): void
    {
        $this->authorizeAdmin();
        $this->error = null;
        $this->message = null;

        try {
            $inspector->validateKeyPair($this->certPem, $this->keyPem);

            $directory = $config->draftsDirectory();

            if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
                throw new RuntimeException('Could not create the caddy drafts directory.');
            }

            $suffix = now()->format('Ymd-His').'-'.bin2hex(random_bytes(4));
            $certDraft = $directory.'/cert-'.$suffix.'.pem';
            $keyDraft = $directory.'/key-'.$suffix.'.pem';

            file_put_contents($certDraft, trim($this->certPem)."\n", LOCK_EX);
            file_put_contents($keyDraft, trim($this->keyPem)."\n", LOCK_EX);
            @chmod($keyDraft, 0600);

            try {
                $agent->installCertificate((string) $this->domain->domain, $certDraft, $keyDraft);
            } finally {
                @unlink($certDraft);
                @unlink($keyDraft);
            }

            $this->domain->forceFill(['ssl_mode' => Domain::SSL_MODE_CUSTOM])->save();
            $manager->sync((string) (auth()->user()?->email ?? 'panel'));

            app(ActivityLogger::class)->log(
                'domain.ssl.custom',
                "Installed a custom certificate for {$this->domain->domain}",
                ['domain' => $this->domain->domain],
                subject: $this->domain,
            );

            $this->certPem = '';
            $this->keyPem = '';
            $this->message = 'Custom certificate installed. The Caddy config change is applied by the scheduler within a minute.';
            Notification::make()->title('Custom certificate installed')->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not install the custom certificate')->body($exception->getMessage())->danger()->send();
        }
    }

    public function useAuto(CaddyAgent $agent, DomainManager $manager): void
    {
        $this->authorizeAdmin();
        $this->error = null;
        $this->message = null;

        try {
            $agent->removeCertificate((string) $this->domain->domain);
        } catch (Throwable $exception) {
            // Removing the unused files is best-effort; switching the config back is what matters.
            report($exception);
        }

        $this->domain->forceFill(['ssl_mode' => Domain::SSL_MODE_AUTO])->save();
        $manager->sync((string) (auth()->user()?->email ?? 'panel'));

        app(ActivityLogger::class)->log(
            'domain.ssl.auto',
            "Switched {$this->domain->domain} back to automatic Caddy certificates",
            ['domain' => $this->domain->domain],
            subject: $this->domain,
        );

        $this->message = 'Switched to automatic Caddy certificates. The Caddy config change is applied within a minute.';
        Notification::make()->title('Automatic certificates enabled')->success()->send();
    }

    public function render(): View
    {
        return view('livewire.domain-ssl-panel', [
            'inspection' => $this->inspection(),
        ]);
    }

    private function authorizeAdmin(): void
    {
        $user = auth()->user();

        if ($user?->isAdmin() ?? false) {
            return;
        }

        if ($user?->isClient() && $user->client_id !== null && (int) $this->domain->client_id === (int) $user->client_id) {
            return;
        }

        abort(403);
    }
}
