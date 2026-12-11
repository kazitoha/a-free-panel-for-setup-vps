<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageConfig;
use App\Models\CaddyConfigChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class ManageConfigPageTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-caddy-page-'.bin2hex(random_bytes(6));
        $this->directory = $this->base.'/caddy';
        mkdir($this->directory, 0755, true);

        file_put_contents($this->directory.'/Caddyfile', "{\n\tadmin off\n}\n");

        config([
            'panel.caddy_config_path' => $this->directory,
            'panel.caddy_drafts_path' => $this->base.'/drafts',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_caddy_page_loads_and_shows_the_configuration(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin/caddy')
            ->assertOk()
            ->assertSee('Web server configuration');
    }

    public function test_saving_queues_a_change_and_cancelling_removes_it(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $component = Livewire::test(ManageConfig::class)
            ->assertSet('path', $this->directory.'/Caddyfile')
            ->set('contents', "{\n\tadmin off\n\tauto_https off\n}\n")
            ->call('save')
            ->assertHasNoErrors();

        $change = CaddyConfigChange::query()->firstOrFail();

        $this->assertSame('requested', $change->status);
        $this->assertSame($user->email, $change->requested_by);
        $this->assertFileExists($change->draft_path);

        $component->call('cancelChange', $change->getKey());

        $this->assertSame('cancelled', $change->fresh()->status);
    }

    public function test_a_duplicate_pending_change_is_reported_without_losing_the_draft(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        CaddyConfigChange::query()->create([
            'target_path' => $this->directory.'/Caddyfile',
            'draft_path' => $this->directory.'/draft.caddy',
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        Livewire::test(ManageConfig::class)
            ->set('contents', '{ }')
            ->call('save')
            ->assertNotified();

        $this->assertSame(1, CaddyConfigChange::query()->count());
    }
}
