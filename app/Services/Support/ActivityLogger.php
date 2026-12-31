<?php

namespace App\Services\Support;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

class ActivityLogger
{
    /**
     * Record one auditable action. Logging must never break the action itself,
     * so a failed insert is reported and swallowed.
     *
     * @param  array<string, mixed>  $properties
     */
    public function log(
        string $event,
        string $description,
        array $properties = [],
        ?Model $subject = null,
        ?string $actor = null,
    ): ?ActivityLog {
        try {
            $user = auth()->user();
            $user = $user instanceof User ? $user : null;

            [$ipAddress, $userAgent] = $this->requestContext();

            return ActivityLog::query()->create([
                'user_id' => $user?->getKey(),
                'actor' => $actor ?? $this->actorName($user),
                'event' => $event,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject?->getKey(),
                'description' => Str::limit($description, 1000),
                'properties' => $properties === [] ? null : $properties,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function actorName(?Authenticatable $user): string
    {
        if ($user === null) {
            return 'System';
        }

        $email = $user->getAttribute('email');

        if (is_string($email) && $email !== '') {
            return $email;
        }

        $name = $user->getAttribute('name');

        return is_string($name) && $name !== ''
            ? $name
            : (string) $user->getAuthIdentifier();
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function requestContext(): array
    {
        if (! app()->bound('request')) {
            return [null, null];
        }

        $request = request();
        $userAgent = $request->userAgent();

        return [
            $request->ip(),
            is_string($userAgent) ? Str::limit($userAgent, 500) : null,
        ];
    }
}
