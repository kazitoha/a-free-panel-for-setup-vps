<?php

namespace App\Observers;

use App\Models\Site;
use App\Services\Support\ActivityLogger;
use Illuminate\Database\Eloquent\Model;

class SiteObserver
{
    /**
     * Monitoring writes (status, response time, SSL dates) come from the CLI
     * scheduler without an authenticated user. Only panel edits are audited.
     */
    private const AUDITED = [
        'name',
        'url',
        'type',
        'document_root',
        'php_version',
        'server',
        'is_active',
        'notifications_enabled',
        'sort_order',
        'notes',
    ];

    public function __construct(private ActivityLogger $activity) {}

    public function created(Site $site): void
    {
        if (! auth()->check()) {
            return;
        }

        $this->activity->log(
            'site.create',
            "Added site {$site->name} ({$site->url})",
            ['url' => $site->url, 'type' => $site->type],
            subject: $site,
        );
    }

    public function updated(Site $site): void
    {
        if (! auth()->check()) {
            return;
        }

        $changed = array_values(array_filter(
            array_keys($site->getDirty()),
            fn (string $attribute): bool => in_array($attribute, self::AUDITED, true),
        ));

        if ($changed === []) {
            return;
        }

        $this->activity->log(
            'site.update',
            "Updated site {$site->name}: ".implode(', ', $changed),
            $this->changes($site, $changed),
            subject: $site,
        );
    }

    public function deleted(Site $site): void
    {
        if (! auth()->check()) {
            return;
        }

        $this->activity->log(
            'site.delete',
            "Deleted site {$site->name} ({$site->url})",
            ['url' => $site->url],
            subject: $site,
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
                'from' => $this->readable($model->getOriginal($attribute)),
                'to' => $this->readable($model->getAttribute($attribute)),
            ];
        }

        return ['changes' => $changes];
    }

    private function readable(mixed $value): mixed
    {
        return is_bool($value) ? ($value ? 'yes' : 'no') : $value;
    }
}
