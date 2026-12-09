<?php

namespace Tests\Feature;

use App\Filament\Pages\LogViewer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class LogViewerPageTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/panel-logs-page-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0755, true);
        $this->logPath = $this->directory.'/laravel.log';

        file_put_contents($this->logPath, implode("\n", [
            '[2026-12-09 10:00:00] production.INFO: All good',
            '[2026-12-09 10:01:00] production.ERROR: Boom',
        ]));

        config(['panel.log_viewer_paths' => [$this->directory]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_log_viewer_page_loads(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/logs')->assertOk()->assertSee('Boom');
    }

    public function test_it_filters_entries_and_clears_the_log(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $component = Livewire::test(LogViewer::class)
            ->assertSet('file', $this->logPath)
            ->assertCount('entries', 2)
            ->set('level', 'error')
            ->assertCount('entries', 1)
            ->set('level', 'all')
            ->set('search', 'boom')
            ->assertCount('entries', 1)
            ->set('search', '')
            ->assertCount('entries', 2);

        $component->call('clearFile')->assertHasNoErrors();

        $this->assertSame('', file_get_contents($this->logPath));
        $this->assertCount(0, $component->get('entries'));
    }
}
