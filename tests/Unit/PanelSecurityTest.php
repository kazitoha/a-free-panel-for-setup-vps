<?php

namespace Tests\Unit;

use App\Rules\ValidIpOrCidr;
use App\Services\Security\PanelSecurity;
use PHPUnit\Framework\TestCase;

class PanelSecurityTest extends TestCase
{
    public function test_ip_matching_handles_exact_addresses(): void
    {
        $security = new PanelSecurity;

        $this->assertTrue($security->ipMatches('203.0.113.5', '203.0.113.5'));
        $this->assertFalse($security->ipMatches('203.0.113.6', '203.0.113.5'));
        $this->assertTrue($security->ipMatches('2001:db8::1', '2001:db8::1'));
    }

    public function test_ip_matching_handles_cidr_ranges_at_the_boundaries(): void
    {
        $security = new PanelSecurity;

        $this->assertTrue($security->ipMatches('203.0.113.0', '203.0.113.0/24'));
        $this->assertTrue($security->ipMatches('203.0.113.255', '203.0.113.0/24'));
        $this->assertFalse($security->ipMatches('203.0.114.0', '203.0.113.0/24'));
        $this->assertTrue($security->ipMatches('10.1.2.3', '10.0.0.0/8'));
        $this->assertFalse($security->ipMatches('11.0.0.1', '10.0.0.0/8'));
    }

    public function test_ip_matching_handles_prefixes_that_are_not_byte_aligned(): void
    {
        $security = new PanelSecurity;

        $this->assertTrue($security->ipMatches('192.168.1.63', '192.168.1.0/26'));
        $this->assertFalse($security->ipMatches('192.168.1.64', '192.168.1.0/26'));
    }

    public function test_ip_matching_handles_ipv6_ranges(): void
    {
        $security = new PanelSecurity;

        $this->assertTrue($security->ipMatches('2001:db8:1::5', '2001:db8::/32'));
        $this->assertFalse($security->ipMatches('2001:db9::5', '2001:db8::/32'));
        $this->assertFalse($security->ipMatches('203.0.113.5', '2001:db8::/32'));
    }

    public function test_entries_are_normalized_from_mixed_input(): void
    {
        $this->assertSame(
            ['203.0.113.5', '203.0.113.0/24', '2001:db8::1'],
            PanelSecurity::entries("203.0.113.5, 203.0.113.5\n# comment\n203.0.113.0/24\n2001:db8::1"),
        );
    }

    public function test_invalid_entries_are_reported(): void
    {
        $this->assertSame(
            ['999.1.1.1', '10.0.0.0/99', 'nope'],
            PanelSecurity::invalidEntries("203.0.113.5\n999.1.1.1\n10.0.0.0/99\nnope"),
        );

        $this->assertSame([], PanelSecurity::invalidEntries('203.0.113.0/24'));
    }

    public function test_valid_ip_or_cidr_rule(): void
    {
        $this->assertTrue(ValidIpOrCidr::isValid('203.0.113.5'));
        $this->assertTrue(ValidIpOrCidr::isValid('203.0.113.0/24'));
        $this->assertTrue(ValidIpOrCidr::isValid('2001:db8::/32'));
        $this->assertFalse(ValidIpOrCidr::isValid('203.0.113.5/33'));
        $this->assertFalse(ValidIpOrCidr::isValid('203.0.113.0/-1'));
        $this->assertFalse(ValidIpOrCidr::isValid(''));
        $this->assertFalse(ValidIpOrCidr::isValid('example.com'));
    }
}
