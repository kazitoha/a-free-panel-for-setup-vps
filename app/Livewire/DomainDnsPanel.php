<?php

namespace App\Livewire;

use App\Models\Domain;
use App\Services\Dns\CloudflareClient;
use App\Services\Dns\DnsManager;
use App\Services\Dns\DnsPresetManager;
use App\Services\Dns\DnsZoneCodec;
use App\Services\Dns\PowerDnsClient;
use App\Services\Domains\DomainProvisioner;
use App\Services\Support\ActivityLogger;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Per-domain DNS record editor. Rendered inside the Domains table DNS modal,
 * so admins can view and change records without a separate DNS zones page.
 */
class DomainDnsPanel extends Component
{
    public Domain $domain;

    public string $zone = '';

    /**
     * @var array{name: string, type: string, ttl: int|string, content: string, priority: string}
     */
    public array $newRecord = [
        'name' => '@',
        'type' => 'A',
        'ttl' => 3600,
        'content' => '',
        'priority' => '',
    ];

    /**
     * @var array{name: string, type: string, ttl: int|string, content: string, priority: string}|null
     */
    public ?array $editRecord = null;

    public ?int $editingIndex = null;

    public ?string $error = null;

    public string $preset = 'mailu';

    public string $importText = '';

    public string $exportText = '';

    /**
     * @var list<array{name: string, type: string, ttl: int, content: string, disabled: bool}>|null
     */
    private ?array $recordsCache = null;

    public function mount(Domain $domain): void
    {
        $this->authorizeAdmin();

        $this->domain = $domain;
        $this->zone = $this->resolveZone();

        if ($domain->dns_zone === null && ! $domain->usesCloudflareDns()) {
            $this->ensureZone();
        }
    }

    public function configured(): bool
    {
        return app(PowerDnsClient::class)->configured();
    }

    public function cloudflareConfigured(): bool
    {
        return app(CloudflareClient::class)->configured($this->domain->cloudflare_api_token);
    }

    /**
     * Make sure the domain has a PowerDNS zone before showing records. When
     * no zone exists yet the panel creates one with default A records so the
     * DNS button works without a separate zone setup step.
     */
    public function ensureZone(): void
    {
        $this->authorizeAdmin();

        $this->error = null;
        $this->recordsCache = null;

        if ($this->domain->usesCloudflareDns() || ! $this->configured()) {
            return;
        }

        try {
            $client = app(PowerDnsClient::class);

            if ($this->domain->dns_zone === null) {
                $existing = $client->findZone($this->zone);

                if ($existing === null) {
                    app(DomainProvisioner::class)->createDnsZone($this->domain);
                    $this->domain->refresh();
                } else {
                    $this->domain->forceFill(['dns_zone' => $this->zone])->saveQuietly();
                }
            }

            $this->zone = $this->resolveZone();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
        }
    }

    public function recreateZone(): void
    {
        $this->authorizeAdmin();

        $this->domain->forceFill(['dns_zone' => null])->saveQuietly();
        $this->zone = $this->resolveZone();
        $this->ensureZone();
    }

    public function refreshRecords(): void
    {
        $this->error = null;
        $this->recordsCache = null;
    }

    public function applyPreset(DnsPresetManager $presets): void
    {
        $this->authorizeAdmin();
        $this->error = null;

        try {
            $result = $presets->apply($this->domain, $this->preset);

            app(ActivityLogger::class)->log('dns.preset', "Applied the {$this->preset} DNS preset to {$this->zone}", [
                'zone' => $this->zone,
                'preset' => $this->preset,
                'created' => $result['created'],
                'existing' => $result['existing'],
            ], subject: $this->domain);

            Notification::make()
                ->title('DNS preset applied')
                ->body(sprintf('%d record(s) created, %d already present.', $result['created'], $result['existing']))
                ->success()
                ->send();

            $this->recordsCache = null;
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not apply the DNS preset')->body($exception->getMessage())->danger()->send();
        }
    }

    public function loadExport(DnsZoneCodec $codec): void
    {
        $this->authorizeAdmin();
        $this->error = null;

        try {
            $this->exportText = $codec->export($this->zone, app(DnsManager::class)->records($this->domain));
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
        }
    }

    public function importZone(DnsZoneCodec $codec, DnsManager $dns): void
    {
        $this->authorizeAdmin();
        $this->error = null;

        $this->validate([
            'importText' => ['required', 'string', 'max:20000'],
        ]);

        try {
            $records = $codec->parse($this->importText, $this->zone);
            $created = 0;

            foreach ($records as $record) {
                if ($dns->ensureRecord($this->domain, $record['name'], $record['type'], $record['content'], $record['ttl'], $record['priority']) === 'created') {
                    $created++;
                }
            }

            app(ActivityLogger::class)->log('dns.import', "Imported {$created} DNS record(s) into {$this->zone}", [
                'zone' => $this->zone,
                'created' => $created,
            ], subject: $this->domain);

            $this->importText = '';
            $this->recordsCache = null;

            Notification::make()->title('DNS records imported')->body("{$created} record(s) created.")->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not import DNS records')->body($exception->getMessage())->danger()->send();
        }
    }

    /**
     * @return list<array{name: string, type: string, ttl: int, content: string, disabled: bool}>
     */
    public function records(): array
    {
        if ($this->domain->usesCloudflareDns() || ! $this->configured() || $this->zone === '') {
            return [];
        }

        if ($this->recordsCache !== null) {
            return $this->recordsCache;
        }

        try {
            return $this->recordsCache = app(PowerDnsClient::class)->records($this->zone);
        } catch (Throwable $exception) {
            $this->error ??= $exception->getMessage();

            return [];
        }
    }

    public function createRecord(): void
    {
        $this->authorizeAdmin();

        if ($this->zone === '') {
            return;
        }

        $this->newRecord['priority'] = filled($this->newRecord['priority'] ?? null)
            ? (string) $this->newRecord['priority']
            : null;

        $validated = $this->validate([
            'newRecord.name' => ['required', 'string', 'max:253'],
            'newRecord.type' => ['required', Rule::in(PowerDnsClient::RECORD_TYPES)],
            'newRecord.ttl' => ['required', 'integer', 'min:60', 'max:86400'],
            'newRecord.content' => ['required', 'string', 'max:2000'],
            'newRecord.priority' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ], [], [
            'newRecord.name' => 'record name',
            'newRecord.type' => 'record type',
            'newRecord.ttl' => 'TTL',
            'newRecord.content' => 'content',
            'newRecord.priority' => 'priority',
        ]);

        try {
            app(PowerDnsClient::class)->addRecord(
                $this->zone,
                $validated['newRecord']['name'],
                $validated['newRecord']['type'],
                $validated['newRecord']['content'],
                (int) $validated['newRecord']['ttl'],
                filled($validated['newRecord']['priority'] ?? null) ? (int) $validated['newRecord']['priority'] : null,
            );

            app(ActivityLogger::class)->log('dns.record.create', "Added {$validated['newRecord']['type']} record to {$this->zone}", [
                'zone' => $this->zone,
                'name' => $validated['newRecord']['name'],
                'type' => $validated['newRecord']['type'],
            ], subject: $this->domain);

            Notification::make()->title('DNS record added')->success()->send();
            $this->newRecord = ['name' => '@', 'type' => 'A', 'ttl' => 3600, 'content' => '', 'priority' => ''];
            $this->recordsCache = null;
            $this->error = null;
        } catch (Throwable $exception) {
            Notification::make()->title('Could not add the DNS record')->body($exception->getMessage())->danger()->send();
        }
    }

    public function startEdit(int $index): void
    {
        $this->authorizeAdmin();

        $record = $this->records()[$index] ?? null;

        if ($record === null) {
            return;
        }

        $this->editingIndex = $index;
        $this->editRecord = [
            'name' => $record['name'],
            'type' => $record['type'],
            'ttl' => $record['ttl'],
            'content' => $record['content'],
            'priority' => '',
        ];
    }

    public function cancelEdit(): void
    {
        $this->editingIndex = null;
        $this->editRecord = null;
    }

    public function saveEdit(): void
    {
        $this->authorizeAdmin();

        if ($this->zone === '' || $this->editingIndex === null || $this->editRecord === null) {
            return;
        }

        $original = $this->records()[$this->editingIndex] ?? null;

        if ($original === null) {
            $this->cancelEdit();

            return;
        }

        $this->editRecord['priority'] = filled($this->editRecord['priority'] ?? null)
            ? (string) $this->editRecord['priority']
            : null;

        $validated = $this->validate([
            'editRecord.name' => ['required', 'string', 'max:253'],
            'editRecord.type' => ['required', Rule::in(PowerDnsClient::RECORD_TYPES)],
            'editRecord.ttl' => ['required', 'integer', 'min:60', 'max:86400'],
            'editRecord.content' => ['required', 'string', 'max:2000'],
            'editRecord.priority' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ], [], [
            'editRecord.name' => 'record name',
            'editRecord.type' => 'record type',
            'editRecord.ttl' => 'TTL',
            'editRecord.content' => 'content',
            'editRecord.priority' => 'priority',
        ]);

        try {
            app(PowerDnsClient::class)->updateRecord(
                $this->zone,
                $original['name'],
                $original['type'],
                $original['content'],
                $validated['editRecord']['name'],
                $validated['editRecord']['type'],
                $validated['editRecord']['content'],
                (int) $validated['editRecord']['ttl'],
                filled($validated['editRecord']['priority'] ?? null) ? (int) $validated['editRecord']['priority'] : null,
            );

            app(ActivityLogger::class)->log('dns.record.update', "Updated DNS record in {$this->zone}", [
                'zone' => $this->zone,
                'from' => $original,
                'to' => $validated['editRecord'],
            ], subject: $this->domain);

            Notification::make()->title('DNS record updated')->success()->send();
            $this->cancelEdit();
            $this->recordsCache = null;
            $this->error = null;
        } catch (Throwable $exception) {
            Notification::make()->title('Could not update the DNS record')->body($exception->getMessage())->danger()->send();
        }
    }

    public function deleteRecord(int $index): void
    {
        $this->authorizeAdmin();

        if ($this->zone === '') {
            return;
        }

        $record = $this->records()[$index] ?? null;

        if ($record === null) {
            return;
        }

        if ($record['type'] === 'SOA') {
            Notification::make()->title('The SOA record cannot be deleted')->warning()->send();

            return;
        }

        try {
            app(PowerDnsClient::class)->deleteRecord($this->zone, $record['name'], $record['type'], $record['content']);

            app(ActivityLogger::class)->log('dns.record.delete', "Deleted {$record['type']} record from {$this->zone}", [
                'zone' => $this->zone,
                'record' => $record,
            ], subject: $this->domain);

            Notification::make()->title('DNS record deleted')->success()->send();
            $this->recordsCache = null;
            $this->error = null;

            if ($this->editingIndex === $index) {
                $this->cancelEdit();
            }
        } catch (Throwable $exception) {
            Notification::make()->title('Could not delete the DNS record')->body($exception->getMessage())->danger()->send();
        }
    }

    public function provisionCloudflare(): void
    {
        $this->authorizeAdmin();

        $this->error = null;

        try {
            $result = app(DomainProvisioner::class)->provisionCloudflareDns($this->domain);
            $this->domain->refresh();

            Notification::make()
                ->title($this->cloudflareConfigured() ? 'Cloudflare DNS updated' : 'Cloudflare DNS needs manual records')
                ->body($result['message'])
                ->success()
                ->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not update Cloudflare DNS')->body($exception->getMessage())->danger()->send();
        }
    }

    /**
     * @return list<array{name: string, type: string, ttl: int, content: string, proxied: bool, disabled: bool}>
     */
    public function cloudflareRecords(): array
    {
        if (! $this->domain->usesCloudflareDns() || ! $this->cloudflareConfigured()) {
            return [];
        }

        try {
            return app(CloudflareClient::class)->records($this->domain, $this->domain->cloudflare_api_token);
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();

            return [];
        }
    }

    public function render(): View
    {
        return view('livewire.domain-dns-panel', [
            'configured' => $this->configured(),
            'records' => $this->records(),
            'isCloudflare' => $this->domain->usesCloudflareDns(),
            'cloudflareConfigured' => $this->cloudflareConfigured(),
            'cloudflareRecords' => $this->cloudflareRecords(),
            'serverIp' => app(DomainProvisioner::class)->serverIp() ?? 'this server IP',
        ]);
    }

    private function resolveZone(): string
    {
        return rtrim(strtolower((string) ($this->domain->dns_zone ?: $this->domain->domain)), '.');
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

        throw new HttpException(403);
    }
}
