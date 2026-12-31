<?php

namespace Tests\Feature;

use App\Services\Operations\PackageUpdates;
use Tests\TestCase;

class PackageUpdatesCommandTest extends TestCase
{
    public function test_it_refreshes_the_cached_list_after_processing_updates(): void
    {
        $service = new class extends PackageUpdates
        {
            /** @var list<string> */
            public array $calls = [];

            public function runRequested(): int
            {
                $this->calls[] = 'run';

                return 1;
            }

            public function refreshCachedList(): array
            {
                $this->calls[] = 'refresh';

                return [];
            }
        };

        $this->instance(PackageUpdates::class, $service);

        $this->artisan('updates:run')->assertSuccessful();

        $this->assertSame(['run', 'refresh'], $service->calls);
    }

    public function test_it_skips_the_refresh_when_nothing_was_requested(): void
    {
        $service = new class extends PackageUpdates
        {
            /** @var list<string> */
            public array $calls = [];

            public function runRequested(): int
            {
                $this->calls[] = 'run';

                return 0;
            }

            public function refreshCachedList(): array
            {
                $this->calls[] = 'refresh';

                return [];
            }
        };

        $this->instance(PackageUpdates::class, $service);

        $this->artisan('updates:run')->assertSuccessful();

        $this->assertSame(['run'], $service->calls);
    }
}
