<?php

namespace Tests\Feature;

use App\Services\Dns\PowerDnsRuntimeConfig;
use Tests\TestCase;

class PowerDnsRuntimeConfigTest extends TestCase
{
    public function test_it_loads_the_connection_written_by_the_installer(): void
    {
        $path = sys_get_temp_dir().'/pdns-runtime-'.bin2hex(random_bytes(5)).'.env';

        file_put_contents($path, implode("\n", [
            '# written by the installer',
            'PDNS_API_URL=http://127.0.0.1:8081',
            'PDNS_API_KEY=auto-generated-key',
            'PDNS_SERVER_ID=localhost',
            'PDNS_DEFAULT_NAMESERVERS=ns1.example.com, ns2.example.com',
        ]));

        try {
            $config = PowerDnsRuntimeConfig::load($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame('http://127.0.0.1:8081', $config['api_url']);
        $this->assertSame('auto-generated-key', $config['api_key']);
        $this->assertSame('localhost', $config['server_id']);
        $this->assertSame(['ns1.example.com', 'ns2.example.com'], $config['default_nameservers']);
    }

    public function test_missing_file_returns_an_empty_connection(): void
    {
        $config = PowerDnsRuntimeConfig::load('/tmp/does-not-exist-panel-pdns.env');

        $this->assertSame('', $config['api_url']);
        $this->assertSame('', $config['api_key']);
        $this->assertSame('', $config['server_id']);
        $this->assertSame([], $config['default_nameservers']);
    }
}
