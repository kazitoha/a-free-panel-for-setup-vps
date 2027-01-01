<?php

namespace App\Observers;

use App\Models\Domain;
use App\Services\Support\ActivityLogger;
use Illuminate\Database\Eloquent\Model;

class DomainObserver
{
    /**
     * Attributes worth recording in the audit log when an admin edits a domain.
     */
    private const AUDITED = [
        'domain',
        'type',
        'document_root',
        'app_root',
        'php_version',
        'proxy_target',
        'is_active',
        'notes',
        'dns_zone',
        'database_name',
        'database_user',
        'scheduler_enabled',
        'queue_worker_enabled',
        'deploy_command',
        'pre_deploy_command',
        'post_deploy_command',
        'rollback_command',
        'health_check_url',
        'release_strategy',
    ];

    public function __construct(private ActivityLogger $activity) {}

    public function created(Domain $domain): void
    {
        if (! auth()->check()) {
            return;
        }

        $this->activity->log(
            'domain.create',
            "Added domain {$domain->domain}",
            [
                'type' => $domain->type,
                'document_root' => $domain->document_root,
                'proxy_target' => $domain->proxy_target,
            ],
            subject: $domain,
        );
    }

    public function updated(Domain $domain): void
    {
        if (! auth()->check()) {
            return;
        }

        $changed = array_values(array_filter(
            array_keys($domain->getDirty()),
            fn (string $attribute): bool => in_array($attribute, self::AUDITED, true),
        ));

        if ($changed === []) {
            return;
        }

        $this->activity->log(
            'domain.update',
            "Updated domain {$domain->domain}: ".implode(', ', $changed),
            $this->changes($domain, $changed),
            subject: $domain,
        );
    }

    public function deleted(Domain $domain): void
    {
        if (! auth()->check()) {
            return;
        }

        $this->activity->log(
            'domain.delete',
            "Deleted domain {$domain->domain}",
            ['type' => $domain->type],
            subject: $domain,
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
