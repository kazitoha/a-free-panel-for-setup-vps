<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageServices;
use App\Models\ServiceAction;
use App\Models\User;
use App\Services\Operations\ServiceActionRunner;
use App\Services\Operations\ServiceAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class ServiceControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_service_or_action_is_rejected(): void
    {
        $runner = app(ServiceActionRunner::class);

        $this->expectException(RuntimeException::class);
        $runner->request('sshd', 'restart', 'admin@example.com');
    }

    public function test_action_is_rejected_when_one_is_already_pending(): void
    {
        $runner = app(ServiceActionRunner::class);
        $runner->request('caddy', 'reload', 'admin@example.com');

        $this->expectException(RuntimeException::class);
        $runner->request('caddy', 'restart', 'admin@example.com');
    }

    public function test_admin_can_queue_a_service_action_from_the_page(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ManageServices::class)
            ->call('requestAction', 'caddy', 'reload')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('service_actions', [
            'service' => 'caddy',
            'action' => 'reload',
            'status' => ServiceAction::STATUS_REQUESTED,
        ]);
        $this->assertDatabaseHas('activity_logs', ['event' => 'service.request']);
    }

    public function test_scheduler_runs_queued_actions_through_the_agent(): void
    {
        $action = ServiceAction::query()->create([
            'service' => 'caddy',
            'action' => 'reload',
            'status' => ServiceAction::STATUS_REQUESTED,
            'requested_by' => 'admin@example.com',
        ]);

        Cache::put('server.services', ['caddy' => 'active'], 60);

        $this->mock(ServiceAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reload')->once()->with('caddy')->andReturn([
                'ok' => true,
                'message' => 'reload caddy completed',
                'output' => '',
            ]);
        });

        $this->artisan('services:run')->assertSuccessful();

        $action->refresh();
        $this->assertSame(ServiceAction::STATUS_SUCCESS, $action->status);
        $this->assertNotNull($action->completed_at);
        $this->assertFalse(Cache::has('server.services'));
        $this->assertDatabaseHas('activity_logs', ['event' => 'service.run', 'subject_id' => $action->id]);
    }

    public function test_failed_agent_call_marks_the_action_failed(): void
    {
        $action = ServiceAction::query()->create([
            'service' => 'php8.4-fpm',
            'action' => 'restart',
            'status' => ServiceAction::STATUS_REQUESTED,
        ]);

        $this->mock(ServiceAgent::class, function (MockInterface $mock): void {
            $mock->shouldReceive('restart')->once()->with('php8.4-fpm')->andThrow(new RuntimeException('systemctl failed'));
        });

        $this->artisan('services:run')->assertFailed();

        $action->refresh();
        $this->assertSame(ServiceAction::STATUS_FAILED, $action->status);
        $this->assertStringContainsString('systemctl failed', (string) $action->message);
    }
}
