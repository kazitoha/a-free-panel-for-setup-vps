<?php

namespace App\Filament\Pages;

use App\Services\ActivityLogger;
use App\Services\PowerDnsClient;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\Rule;
use Throwable;
use UnitEnum;

class ManageDns extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Sites';

    protected static ?string $navigationLabel = 'DNS zones';

    protected static ?string $title = 'DNS zones';

    protected static ?string $slug = 'dns';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.manage-dns';

    public ?string $zone = null;

    /**
     * @var array{name: string, nameservers: string}
     */
    public array $newZone = ['name' => '', 'nameservers' => ''];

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

    /**
     * @var list<array{name: string, type: string, ttl: int, content: string, disabled: bool}>|null
     */
    private ?array $recordsCache = null;

    /**
     * @var list<array{id: string, name: string, kind: string, serial: ?string}>|null
     */
    private ?array $zonesCache = null;

    public function mount(): void
    {
        $requested = trim((string) request()->query('zone', ''));

        if ($requested !== '' && preg_match('/^[a-z0-9.-]+$/i', $requested) === 1) {
            $this->zone = $requested;
        }

        if (filled(config('panel.pdns_default_nameservers'))) {
            $this->newZone['nameservers'] = implode(', ', (array) config('panel.pdns_default_nameservers'));
        }
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function configured(): bool
    {
        return app(PowerDnsClient::class)->configured();
    }

    /**
     * @return list<array{id: string, name: string, kind: string, serial: ?string}>
     */
    public function zones(): array
    {
        $client = app(PowerDnsClient::class);

        if (! $client->configured()) {
            return [];
        }

        if ($this->zonesCache !== null) {
            return $this->zonesCache;
        }

        try {
            return $this->zonesCache = $client->zones();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();

            return [];
        }
    }

    /**
     * @return list<array{name: string, type: string, ttl: int, content: string, disabled: bool}>
     */
    public function records(): array
    {
        if ($this->zone === null) {
            return [];
        }

        if ($this->recordsCache !== null) {
            return $this->recordsCache;
        }

        try {
            return $this->recordsCache = app(PowerDnsClient::class)->records($this->zone);
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();

            return [];
        }
    }

    public function openZone(string $zone): void
    {
        $this->zone = rtrim(strtolower($zone), '.');
        $this->error = null;
        $this->recordsCache = null;
        $this->cancelEdit();
    }

    public function backToZones(): void
    {
        $this->zone = null;
        $this->error = null;
        $this->recordsCache = null;
        $this->zonesCache = null;
        $this->cancelEdit();
    }

    public function createZone(): void
    {
        $validated = $this->validate([
            'newZone.name' => ['required', 'string', 'max:253', 'regex:/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/'],
            'newZone.nameservers' => ['nullable', 'string', 'max:500'],
        ], [], ['newZone.name' => 'domain', 'newZone.nameservers' => 'nameservers']);

        $client = app(PowerDnsClient::class);
        $name = strtolower(trim($validated['newZone']['name']));
        $nameservers = array_values(array_filter(array_map('trim', explode(',', (string) ($validated['newZone']['nameservers'] ?? '')))));

        try {
            $client->createZone($name, $nameservers);

            $ip = trim((string) config('panel.server_ip'));

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $client->addRecord($name, '@', 'A', $ip, 3600);
                $client->addRecord($name, 'www', 'A', $ip, 3600);
            }

            app(ActivityLogger::class)->log('dns.zone.create', "Created DNS zone {$name}", ['zone' => $name, 'nameservers' => $nameservers]);

            Notification::make()
                ->title('DNS zone created')
                ->body($name.' is now managed by PowerDNS.')
                ->success()
                ->send();

            $this->newZone = ['name' => '', 'nameservers' => implode(', ', (array) config('panel.pdns_default_nameservers', []))];
            $this->zonesCache = null;
            $this->openZone($name);
        } catch (Throwable $exception) {
            Notification::make()->title('Could not create the DNS zone')->body($exception->getMessage())->danger()->send();
        }
    }

    public function deleteZone(): void
    {
        if ($this->zone === null) {
            return;
        }

        $zone = $this->zone;

        try {
            app(PowerDnsClient::class)->deleteZone($zone);
            app(ActivityLogger::class)->log('dns.zone.delete', "Deleted DNS zone {$zone}", ['zone' => $zone]);

            Notification::make()->title('DNS zone deleted')->body($zone.' was removed from PowerDNS.')->success()->send();
            $this->backToZones();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not delete the DNS zone')->body($exception->getMessage())->danger()->send();
        }
    }

    public function createRecord(): void
    {
        if ($this->zone === null) {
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
            ]);

            Notification::make()->title('DNS record added')->success()->send();
            $this->newRecord = ['name' => '@', 'type' => 'A', 'ttl' => 3600, 'content' => '', 'priority' => ''];
            $this->recordsCache = null;
        } catch (Throwable $exception) {
            Notification::make()->title('Could not add the DNS record')->body($exception->getMessage())->danger()->send();
        }
    }

    public function startEdit(int $index): void
    {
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
        if ($this->zone === null || $this->editingIndex === null || $this->editRecord === null) {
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
            ]);

            Notification::make()->title('DNS record updated')->success()->send();
            $this->cancelEdit();
            $this->recordsCache = null;
        } catch (Throwable $exception) {
            Notification::make()->title('Could not update the DNS record')->body($exception->getMessage())->danger()->send();
        }
    }

    public function deleteRecord(int $index): void
    {
        if ($this->zone === null) {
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
            ]);

            Notification::make()->title('DNS record deleted')->success()->send();
            $this->recordsCache = null;

            if ($this->editingIndex === $index) {
                $this->cancelEdit();
            }
        } catch (Throwable $exception) {
            Notification::make()->title('Could not delete the DNS record')->body($exception->getMessage())->danger()->send();
        }
    }
}
