<?php

namespace App\Services\Mail;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for the Mailu admin REST API (v1, Bearer API_TOKEN).
 * Credentials live only in the server .env (MAILU_API_URL / MAILU_API_TOKEN).
 */
class MailuClient
{
    public function configured(): bool
    {
        return trim((string) config('panel.mailu_api_url')) !== ''
            && trim((string) config('panel.mailu_api_token')) !== '';
    }

    public function webUrl(): string
    {
        return rtrim(trim((string) config('panel.mailu_web_url')), '/');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function domains(): array
    {
        $response = $this->request()->get($this->basePath('/domain'));
        $this->throwIfFailed($response, 'Could not load Mailu domains.');

        $data = $response->json();

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function domain(string $name): array
    {
        $name = $this->validateDomain($name);

        $response = $this->request()->get($this->basePath('/domain/'.rawurlencode($name)));
        $this->throwIfFailed($response, "Could not load the Mailu domain {$name}.");

        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    public function createDomain(string $name): void
    {
        $name = $this->validateDomain($name);

        $response = $this->request()->post($this->basePath('/domain'), [
            'name' => $name,
            'max_users' => -1,
            'max_aliases' => -1,
            'max_quota_bytes' => 0,
            'signup_enabled' => false,
        ]);

        $this->throwIfFailed($response, "Could not create the Mailu domain {$name}.");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function users(?string $domain = null): array
    {
        $response = $this->request()->get($this->basePath('/user'));
        $this->throwIfFailed($response, 'Could not load Mailu users.');

        $data = $response->json();
        $users = is_array($data) ? array_values(array_filter($data, 'is_array')) : [];

        if ($domain !== null && trim($domain) !== '') {
            $suffix = '@'.strtolower(trim($domain));
            $users = array_values(array_filter(
                $users,
                fn (array $user): bool => str_ends_with(strtolower((string) ($user['email'] ?? '')), $suffix),
            ));
        }

        return $users;
    }

    public function createUser(string $email, string $password, int $quotaBytes = 0, string $displayName = ''): void
    {
        $email = $this->validateEmail($email);

        if (strlen($password) < 8) {
            throw new RuntimeException('Mailbox passwords must be at least 8 characters.');
        }

        $payload = [
            'email' => $email,
            'raw_password' => $password,
            'quota_bytes' => max(0, $quotaBytes),
            'enabled' => true,
            'enable_imap' => true,
            'enable_pop' => true,
            'spam_enabled' => true,
        ];

        if (trim($displayName) !== '') {
            $payload['displayed_name'] = trim($displayName);
        }

        $response = $this->request()->post($this->basePath('/user'), $payload);
        $this->throwIfFailed($response, "Could not create the mailbox {$email}.");
    }

    public function updateUserPassword(string $email, string $password): void
    {
        $email = $this->validateEmail($email);

        if (strlen($password) < 8) {
            throw new RuntimeException('Mailbox passwords must be at least 8 characters.');
        }

        $response = $this->request()->patch($this->basePath('/user/'.rawurlencode($email)), [
            'raw_password' => $password,
        ]);

        $this->throwIfFailed($response, "Could not update the password for {$email}.");
    }

    public function deleteUser(string $email): void
    {
        $email = $this->validateEmail($email);

        $response = $this->request()->delete($this->basePath('/user/'.rawurlencode($email)));
        $this->throwIfFailed($response, "Could not delete the mailbox {$email}.");
    }

    /**
     * Update settings on an existing mailbox (quota, enabled, spam, forwarding, autoresponder).
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateUser(string $email, array $payload): void
    {
        $email = $this->validateEmail($email);

        $response = $this->request()->patch($this->basePath('/user/'.rawurlencode($email)), $payload);
        $this->throwIfFailed($response, "Could not update the mailbox {$email}.");
    }

    /**
     * Update domain-level settings (quota limits, signup).
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateDomain(string $name, array $payload): void
    {
        $name = $this->validateDomain($name);

        $response = $this->request()->patch($this->basePath('/domain/'.rawurlencode($name)), $payload);
        $this->throwIfFailed($response, "Could not update the mail domain {$name}.");
    }

    public function deleteDomain(string $name): void
    {
        $name = $this->validateDomain($name);

        $response = $this->request()->delete($this->basePath('/domain/'.rawurlencode($name)));
        $this->throwIfFailed($response, "Could not delete the mail domain {$name}.");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function aliases(?string $domain = null): array
    {
        $response = $this->request()->get($this->basePath('/alias'));
        $this->throwIfFailed($response, 'Could not load Mailu aliases.');

        $data = $response->json();
        $aliases = is_array($data) ? array_values(array_filter($data, 'is_array')) : [];

        if ($domain !== null && trim($domain) !== '') {
            $suffix = '@'.strtolower(trim($domain));
            $aliases = array_values(array_filter(
                $aliases,
                fn (array $alias): bool => str_ends_with(strtolower((string) ($alias['email'] ?? '')), $suffix),
            ));
        }

        return $aliases;
    }

    /**
     * @param  list<string>  $destinations
     */
    public function createAlias(string $email, array $destinations): void
    {
        $email = $this->validateEmail($email);

        $destinations = array_values(array_filter(array_map(
            fn (string $destination): string => $this->validateEmail($destination),
            $destinations,
        )));

        if ($destinations === []) {
            throw new RuntimeException('Add at least one valid destination address.');
        }

        $response = $this->request()->post($this->basePath('/alias'), [
            'email' => $email,
            'destination' => $destinations,
        ]);

        $this->throwIfFailed($response, "Could not create the alias {$email}.");
    }

    public function deleteAlias(string $email): void
    {
        $email = $this->validateEmail($email);

        $response = $this->request()->delete($this->basePath('/alias/'.rawurlencode($email)));
        $this->throwIfFailed($response, "Could not delete the alias {$email}.");
    }

    public function validateDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));

        if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
            throw new RuntimeException('Enter a valid domain name, e.g. example.com.');
        }

        return $domain;
    }

    public function validateEmail(string $email): string
    {
        $email = strtolower(trim($email));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Enter a valid email address.');
        }

        return $email;
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) config('panel.mailu_api_url')), '/');
    }

    private function basePath(string $path): string
    {
        $base = $this->baseUrl();

        // Accept either https://host or https://host/api/v1 as MAILU_API_URL.
        if (str_ends_with($base, '/api/v1')) {
            return $base.$path;
        }

        if (str_ends_with($base, '/api')) {
            return $base.'/v1'.$path;
        }

        return $base.'/api/v1'.$path;
    }

    private function request(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Mailu API is not configured. Set MAILU_API_URL and MAILU_API_TOKEN in the server .env.');
        }

        return Http::withToken(trim((string) config('panel.mailu_api_token')))
            ->acceptJson()
            ->asJson()
            ->timeout(15);
    }

    private function throwIfFailed(Response $response, string $fallback): void
    {
        if ($response->successful()) {
            return;
        }

        $data = $response->json();
        $message = is_array($data) ? ($data['message'] ?? $data['error'] ?? null) : null;

        if (is_array($data) && isset($data['errors']) && is_array($data['errors'])) {
            $message = collect($data['errors'])->map(fn ($error): string => (string) (is_array($error) ? ($error['message'] ?? '') : $error))->filter()->implode('; ') ?: $message;
        }

        $detail = is_string($message) && trim($message) !== '' ? trim($message) : 'HTTP '.$response->status();

        throw new RuntimeException($fallback.' '.$detail);
    }
}
