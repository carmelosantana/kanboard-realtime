<?php

namespace RealtimeTests;

use Kanboard\Plugin\Realtime\Model\ClientIp;
use PHPUnit\Framework\TestCase;

/** The client IP the ticket throttle keys on: REMOTE_ADDR, or the right-most untrusted X-Forwarded-For hop behind a trusted proxy. */
final class ClientIpTest extends TestCase
{
    public function testSpoofedForwardedForFromAnUntrustedPeerIsIgnored(): void
    {
        // Mutation: take the left-most forwarded address, as Kanboard's getIpAddress does.
        self::assertSame('203.0.113.9', ClientIp::resolve('203.0.113.9', '198.51.100.1, 198.51.100.2', ''));
        self::assertSame('203.0.113.9', ClientIp::resolve('203.0.113.9', '198.51.100.1', '10.0.0.0/8'));
    }

    public function testBehindTrustedProxiesTheRightMostUntrustedHopWins(): void
    {
        // The client's own (spoofable) entries sit on the left; each trusted proxy appends on the right.
        $trusted = '10.0.0.0/8, 2001:db8:ffff::/48';
        self::assertSame('198.51.100.7', ClientIp::resolve('10.0.0.2', '6.6.6.6, 198.51.100.7', $trusted));
        self::assertSame('198.51.100.7', ClientIp::resolve('10.0.0.2', '6.6.6.6, 198.51.100.7, 10.1.2.3', $trusted));
        self::assertSame('198.51.100.7', ClientIp::resolve('2001:db8:ffff::5', 'junk, 198.51.100.7, not-an-ip, 10.9.9.9', $trusted));
        self::assertSame('10.0.0.2', ClientIp::resolve('10.0.0.2', '', $trusted), 'no forwarded hop: the proxy itself');
        self::assertSame('10.0.0.2', ClientIp::resolve('10.0.0.2', '10.3.3.3', $trusted), 'every hop trusted');
        self::assertSame('10.0.0.2', ClientIp::resolve('10.0.0.2', '198.51.100.7', '10.0.0.0/33, bogus'), 'invalid CIDRs trust nothing');
    }

    public function testAddressesAreCanonical(): void
    {
        self::assertSame('192.0.2.1', ClientIp::canonical('::ffff:192.0.2.1'));
        self::assertSame('192.0.2.1', ClientIp::canonical(' 192.0.2.1 '));
        self::assertSame('2001:db8::1', ClientIp::canonical('2001:DB8:0:0:0:0:0:0001'));
        self::assertSame('2001:db8::1', ClientIp::canonical('2001:db8::0:1'));
        self::assertNull(ClientIp::canonical('not-an-ip'));
        self::assertNull(ClientIp::canonical(''));
        self::assertSame('192.0.2.1', ClientIp::resolve('::ffff:192.0.2.1', '', ''));
        self::assertSame('198.51.100.7', ClientIp::resolve('::ffff:10.0.0.2', '::ffff:198.51.100.7', '10.0.0.0/8'));
        self::assertNull(ClientIp::resolve('', '198.51.100.7', ''));
    }
}
