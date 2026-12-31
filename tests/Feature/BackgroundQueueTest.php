<?php

namespace Tests\Feature;

use App\Livewire\BackgroundQueueIndicator;
use App\Models\CaddyConfigChange;
use App\Models\ComponentInstall;
use App\Models\FirewallRuleChange;
use App\Models\GoogleDriveBackup;
use App\Models\PackageUpdate;
use App\Models\User;
use App\Services\Operations\BackgroundQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class BackgroundQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_it_reports_running_queued_and_finished_jobs(): void
    {
        PackageUpdate::query()->create([
            'package' => 'system-packages',
            'requested_by' => 'admin@example.com',
            'status' => 'running',
        ]);

        PackageUpdate::query()->create([
            'package' => 'php8.6',
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        PackageUpdate::query()->create([
            'package' => 'caddy',
            'requested_by' => 'admin@example.com',
            'status' => 'success',
            'exit_code' => 0,
            'output' => 'done',
        ]);

        $snapshot = app(BackgroundQueue::class)->snapshot();

        $this->assertSame(1, $snapshot['counts']['running']);
        $this->assertSame(1, $snapshot['counts']['queued']);
        $this->assertSame(0, $snapshot['counts']['failed']);
        $this->assertSame('System upgrade (apt)', $snapshot['running'][0]['label']);
        $this->assertSame('PHP 8.6 install', $snapshot['queued'][0]['label']);
        $this->assertCount(1, $snapshot['recent']);
        $this->assertGreaterThanOrEqual(0, $snapshot['percent']);
        $this->assertLessThanOrEqual(100, $snapshot['percent']);
    }

    public function test_it_estimates_progress_from_previous_successes(): void
    {
        PackageUpdate::query()->create([
            'package' => 'caddy',
            'requested_by' => 'admin@example.com',
            'status' => 'success',
            'exit_code' => 0,
            'created_at' => now()->subSeconds(120),
            'updated_at' => now()->subSeconds(60),
        ]);

        $job = PackageUpdate::query()->create([
            'package' => 'caddy',
            'requested_by' => 'admin@example.com',
            'status' => 'running',
        ]);

        $job->forceFill(['updated_at' => now()->subSeconds(30)])->save();

        $snapshot = app(BackgroundQueue::class)->snapshot();
        $percent = $snapshot['running'][0]['percent'];

        $this->assertIsInt($percent);
        $this->assertGreaterThanOrEqual(40, $percent);
        $this->assertLessThanOrEqual(95, $percent);
    }

    public function test_a_running_job_without_history_stays_indeterminate(): void
    {
        PackageUpdate::query()->create([
            'package' => 'caddy',
            'requested_by' => 'admin@example.com',
            'status' => 'running',
        ]);

        $snapshot = app(BackgroundQueue::class)->snapshot();

        $this->assertNull($snapshot['running'][0]['percent']);
    }

    public function test_it_labels_php_uninstall_jobs(): void
    {
        PackageUpdate::query()->create([
            'package' => 'php-uninstall-7.4',
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        $snapshot = app(BackgroundQueue::class)->snapshot();

        $this->assertSame('PHP 7.4 uninstall', $snapshot['queued'][0]['label']);
    }

    public function test_it_collects_every_queue_table(): void
    {
        GoogleDriveBackup::query()->create([
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        FirewallRuleChange::query()->create([
            'operation' => 'allow',
            'port' => 2222,
            'protocol' => 'tcp',
            'requested_by' => 'admin@example.com',
            'status' => 'running',
        ]);

        CaddyConfigChange::query()->create([
            'target_path' => '/etc/caddy/Caddyfile',
            'draft_path' => '/tmp/draft.caddy',
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        ComponentInstall::query()->create([
            'component' => 'mysql',
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        $snapshot = app(BackgroundQueue::class)->snapshot();
        $labels = collect([...$snapshot['running'], ...$snapshot['queued']])->pluck('label')->all();

        $this->assertContains('Google Drive backup', $labels);
        $this->assertContains('Firewall Allow 2222/tcp', $labels);
        $this->assertContains('Apply Caddy config', $labels);
        $this->assertContains('Install MySQL', $labels);
    }

    public function test_finished_jobs_leave_the_list_after_the_window(): void
    {
        $old = PackageUpdate::query()->create([
            'package' => 'caddy',
            'requested_by' => 'admin@example.com',
            'status' => 'success',
        ]);

        $old->forceFill(['updated_at' => now()->subHours(2)])->save();

        $snapshot = app(BackgroundQueue::class)->snapshot();

        $this->assertTrue($snapshot['empty']);
    }

    public function test_the_topbar_widget_shows_the_queue(): void
    {
        PackageUpdate::query()->create([
            'package' => 'php8.6',
            'requested_by' => 'admin@example.com',
            'status' => 'requested',
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Background jobs')
            ->assertSee('PHP 8.6 install');

        Livewire::actingAs($user)
            ->test(BackgroundQueueIndicator::class)
            ->assertSee('PHP 8.6 install')
            ->assertSee('Queued');
    }
}
