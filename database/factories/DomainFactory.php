<?php

namespace Database\Factories;

use App\Models\Domain;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Domain>
 */
class DomainFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $domain = fake()->unique()->domainName();

        return [
            'domain' => $domain,
            'type' => Domain::TYPE_LARAVEL,
            'document_root' => '/var/www/'.$domain.'/public',
            'php_version' => '8.4',
            'proxy_target' => null,
            'is_active' => true,
            'notes' => null,
        ];
    }

    public function proxy(string $target = 'http://127.0.0.1:3000'): static
    {
        return $this->state(fn (): array => [
            'type' => Domain::TYPE_PROXY,
            'document_root' => null,
            'php_version' => null,
            'proxy_target' => $target,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => [
            'is_active' => false,
        ]);
    }
}
