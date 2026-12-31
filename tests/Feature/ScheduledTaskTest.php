<?php

namespace Tests\Feature;

use App\Filament\Resources\ScheduledTasks\Pages\CreateScheduledTask;
use App\Models\ScheduledTask;
use App\Models\User;
use App\Services\Operations\ScheduledTaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduledTaskTest extends TestCase
{
    use RefreshDatabase;

    private function task(array $attributes = []): ScheduledTask
    {
        return ScheduledTask::create(array_merge([
            'name' => 'Say hello',
            'command' => 'echo hello',
            'cron_expression' => '* * * * *',
            'timezone' => 'Asia/Dhaka',
            'is_active' => true,
        ], $attributes));
    }

    public function test_runner_records_successful_output(): void
    {
        $task = $this->task();

        app(ScheduledTaskRunner::class)->run($task);

        $task->refresh();
        $this->assertSame('success', $task->last_status);
        $this->assertSame(0, $task->last_exit_code);
        $this->assertStringContainsString('hello', (string) $task->last_output);
        $this->assertSame(1, $task->run_count);
        $this->assertNotNull($task->last_run_at);
        $this->assertNotNull($task->last_finished_at);
        $this->assertNotNull($task->last_duration_ms);
    }

    public function test_runner_marks_failed_command(): void
    {
        $task = $this->task(['command' => 'echo boom; exit 3']);

        app(ScheduledTaskRunner::class)->run($task);

        $task->refresh();
        $this->assertSame('failed', $task->last_status);
        $this->assertSame(3, $task->last_exit_code);
        $this->assertStringContainsString('boom', (string) $task->last_output);
    }

    public function test_run_requested_executes_and_clears_the_request(): void
    {
        $task = $this->task([
            'is_active' => false,
            'requested_at' => now(),
            'requested_by' => 'admin@smaitbd.com',
        ]);

        $count = app(ScheduledTaskRunner::class)->runRequested();

        $task->refresh();
        $this->assertSame(1, $count);
        $this->assertNull($task->requested_at);
        $this->assertNull($task->requested_by);
        $this->assertSame('success', $task->last_status);
        $this->assertSame(1, $task->run_count);
    }

    public function test_scheduler_page_renders(): void
    {
        $this->task();

        $this->actingAs(User::factory()->create())
            ->get('/admin/scheduler')
            ->assertOk()
            ->assertSee('Say hello');
    }

    public function test_invalid_cron_expression_is_rejected(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateScheduledTask::class)
            ->fillForm([
                'name' => 'Broken task',
                'command' => 'echo hi',
                'cron_expression' => 'not a cron',
                'timezone' => 'Asia/Dhaka',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['cron_expression']);

        $this->assertSame(0, ScheduledTask::query()->count());
    }
}
