<?php

namespace Tests\Feature;

use App\Services\Operations\SetupAgent;
use Tests\TestCase;

class SetupAgentTest extends TestCase
{
    public function test_it_requires_both_the_helper_and_the_installer_copy(): void
    {
        $base = sys_get_temp_dir().'/panel-setup-agent-'.bin2hex(random_bytes(5));
        mkdir($base, 0755, true);

        $agent = $base.'/panel-setup';
        $installer = $base.'/panel-install.sh';

        file_put_contents($agent, "#!/bin/sh\nexit 0\n");
        chmod($agent, 0755);

        config([
            'panel.setup_agent' => $agent,
            'panel.setup_installer' => $installer,
        ]);

        try {
            $setupAgent = app(SetupAgent::class);

            $this->assertFalse($setupAgent->available());

            file_put_contents($installer, "#!/bin/sh\nexit 0\n");

            $this->assertTrue($setupAgent->available());
        } finally {
            @unlink($agent);
            @unlink($installer);
            @rmdir($base);
        }
    }
}
