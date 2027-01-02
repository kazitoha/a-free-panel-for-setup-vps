<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageClients;
use App\Filament\Resources\Domains\Pages\CreateDomain;
use App\Models\Client;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class ClientsTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-clients-'.bin2hex(random_bytes(5));
        mkdir($this->base.'/caddy', 0755, true);
        file_put_contents($this->base.'/caddy/Caddyfile', "{\n\tadmin off\n}\n");

        config([
            'panel.caddy_config_path' => $this->base.'/caddy',
            'panel.caddy_drafts_path' => $this->base.'/drafts',
            'panel.domain_roots' => ['/var/www'],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_admin_can_create_and_edit_a_client(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageClients::class)
            ->set('form.name', 'Acme Hosting')
            ->set('form.email', 'billing@acme.test')
            ->set('form.limit_domains', 2)
            ->set('form.limit_databases', 1)
            ->call('save')
            ->assertHasNoErrors();

        $client = Client::query()->sole();
        $this->assertSame('Acme Hosting', $client->name);
        $this->assertSame(2, $client->limit_domains);
        $this->assertDatabaseHas('activity_logs', ['event' => 'client.create']);

        Livewire::test(ManageClients::class)
            ->call('edit', $client->getKey())
            ->set('form.limit_domains', 5)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(5, $client->fresh()->limit_domains);
    }

    public function test_client_role_user_can_only_see_and_create_domains_within_the_limit(): void
    {
        $client = Client::query()->create(['name' => 'Acme', 'limit_domains' => 1, 'is_active' => true]);
        $user = User::factory()->create(['role' => User::ROLE_CLIENT, 'client_id' => $client->getKey()]);

        Domain::factory()->create(['domain' => 'theirs.example.com', 'client_id' => $client->getKey()]);
        Domain::factory()->create(['domain' => 'other.example.com']);

        $this->actingAs($user);
        $this->assertTrue($user->can('view', Domain::query()->where('domain', 'theirs.example.com')->first()));
        $this->assertFalse($user->can('view', Domain::query()->where('domain', 'other.example.com')->first()));
        $this->assertFalse($user->can('create', Domain::class));

        $this->get('/admin/domains/create')->assertForbidden();

        $this->assertSame(2, Domain::query()->count());
    }

    public function test_client_domain_creation_assigns_the_client(): void
    {
        $client = Client::query()->create(['name' => 'Acme', 'limit_domains' => 3, 'is_active' => true]);
        $user = User::factory()->create(['role' => User::ROLE_CLIENT, 'client_id' => $client->getKey()]);

        $this->actingAs($user);

        Livewire::test(CreateDomain::class)
            ->fillForm([
                'domain' => 'first.example.com',
                'type' => Domain::TYPE_STATIC,
                'document_root' => '/var/www/first.example.com',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $domain = Domain::query()->where('domain', 'first.example.com')->firstOrFail();
        $this->assertSame($client->getKey(), $domain->client_id);
    }
}
