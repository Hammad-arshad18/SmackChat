<?php

namespace Tests\Unit;

use App\Support\OfficeNetwork;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OfficeNetworkTest extends TestCase
{
    #[Test]
    public function it_normalizes_and_matches_office_ips(): void
    {
        $ranges = OfficeNetwork::normalize([
            ' 203.0.113.10 ',
            '203.0.113.0/24',
            'not-an-ip',
            '203.0.113.10',
        ]);

        $this->assertSame(['203.0.113.10', '203.0.113.0/24'], $ranges);
        $this->assertTrue(OfficeNetwork::allows('203.0.113.10', $ranges));
        $this->assertTrue(OfficeNetwork::allows('203.0.113.55', $ranges));
        $this->assertFalse(OfficeNetwork::allows('198.51.100.10', $ranges));
        $this->assertFalse(OfficeNetwork::allows(null, $ranges));
    }

    #[Test]
    public function it_validates_ip_and_cidr_entries(): void
    {
        $this->assertTrue(OfficeNetwork::isValidEntry('203.0.113.10'));
        $this->assertTrue(OfficeNetwork::isValidEntry('203.0.113.0/24'));
        $this->assertTrue(OfficeNetwork::isValidEntry('2001:db8::1'));
        $this->assertFalse(OfficeNetwork::isValidEntry('203.0.113.0/99'));
        $this->assertFalse(OfficeNetwork::isValidEntry('office-wifi'));
        $this->assertFalse(OfficeNetwork::isValidEntry(''));
    }

    #[Test]
    public function it_approves_the_whole_office_behind_an_ipv6_address(): void
    {
        $this->assertSame('203.0.113.10', OfficeNetwork::entryFor('203.0.113.10'));
        $this->assertSame('::1', OfficeNetwork::entryFor('::1'));
        $this->assertNull(OfficeNetwork::entryFor('office-wifi'));

        $entry = OfficeNetwork::entryFor('2001:db8:1:2:aaaa::1');
        $this->assertSame('2001:db8:1:2::/64', $entry);
        $this->assertTrue(OfficeNetwork::allows('2001:db8:1:2:bbbb::9', [$entry]));
        $this->assertFalse(OfficeNetwork::allows('2001:db8:1:3::9', [$entry]));
    }
}
