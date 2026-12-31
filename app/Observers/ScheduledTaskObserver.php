<?php

namespace App\Observers;

use App\Models\ScheduledTask;
use App\Services\Support\ActivityLogger;
use Illuminate\Database\Eloquent\Model;

class ScheduledTaskObserver
{
    private const AUDITED = [
        'name',
        'command',
        'cron_expression',
        'timezone',
        'is_active',
    ];

    public function __construct(private ActivityLogger $activity) {}

    public function created(ScheduledTask $task): void
    {
        if (! auth()->check()) {
            return;
        }

        $this->activity->log(
            'task.create',
            "Created scheduled task {$task->name} ({$task->cron_expression})",
            ['command' => $task->command, 'cron' => $task->cron_expression, 'timezone' => $task->timezone],
            subject: $task,
        );
    }

    public function updated(ScheduledTask $task): void
    {
        if (! auth()->check()) {
            return;
        }

        $changed = array_values(array_filter(
            array_keys($task->getDirty()),
            fn (string $attribute): bool => in_array($attribute, self::AUDITED, true),
        ));

        if ($changed === []) {
            return;
        }

        $this->activity->log(
            'task.update',
            "Updated scheduled task {$task->name}: ".implode(', ', $changed),
            $this->changes($task, $changed),
            subject: $task,
        );
    }

    public function deleted(ScheduledTask $task): void
    {
        if (! auth()->check()) {
            return;
        }

        $this->activity->log(
            'task.delete',
            "Deleted scheduled task {$task->name}",
            ['command' => $task->command, 'cron' => $task->cron_expression],
            subject: $task,
        );
    }

    /**
     * @param  list<string>  $attributes
     * @return array<string, mixed>
     */
    private function changes(Model $model, array $attributes): array
    {
        $changes = [];

        foreach ($attributes as $attribute) {
            $changes[$attribute] = [
                'from' => is_bool($original = $model->getOriginal($attribute)) ? ($original ? 'yes' : 'no') : $original,
                'to' => is_bool($new = $model->getAttribute($attribute)) ? ($new ? 'yes' : 'no') : $new,
            ];
        }

        return ['changes' => $changes];
    }
}
