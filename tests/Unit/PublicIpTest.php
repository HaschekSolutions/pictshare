<?php
// tests/Unit/PublicIpTest.php
//
// is_public_ipv4() / is_public_ipv6() gate the "upload from URL" fetch
// (fetchPublicUrl): anything they call public gets connected to, and the
// response is stored and handed back to the uploader. They must reject every
// address block that is not globally reachable, not just RFC 1918.
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PublicIpTest extends TestCase
{
    public static function nonPublicIPv4(): array
    {
        return array_map(fn($ip) => [$ip], [
            '0.0.0.0', '0.1.2.3',
            '10.0.0.1', '10.255.255.255',
            // GHSA-qgq8-pjrm-q3fg: shared address space / CGNAT
            '100.64.0.0', '100.64.0.2', '100.100.100.100', '100.127.255.255',
            '127.0.0.1', '127.255.255.254',
            '169.254.169.254',
            '172.16.0.1', '172.31.255.255',
            '192.0.0.1', '192.0.0.170',
            '192.0.2.1',
            '192.88.99.1',
            '192.168.0.1', '192.168.255.255',
            '198.18.0.1', '198.19.255.255',
            '198.51.100.1',
            '203.0.113.1',
            '224.0.0.1', '239.255.255.255',
            '240.0.0.1', '255.255.255.255',
        ]);
    }

    public static function publicIPv4(): array
    {
        return array_map(fn($ip) => [$ip], [
            '1.1.1.1', '8.8.8.8', '93.184.216.34',
            // direct neighbours of the blocked ranges
            '9.255.255.255', '11.0.0.0',
            '100.63.255.255', '100.128.0.0',
            '126.255.255.255', '128.0.0.0',
            '169.253.255.255', '169.255.0.0',
            '172.15.255.255', '172.32.0.0',
            '192.0.1.1', '192.0.3.1',
            '192.167.255.255', '192.169.0.0',
            '198.17.255.255', '198.20.0.0',
            '203.0.112.255', '203.0.114.0',
            '223.255.255.255',
        ]);
    }

    public static function nonPublicIPv6(): array
    {
        return array_map(fn($ip) => [$ip], [
            '::', '::1',
            '::ffff:127.0.0.1', '::ffff:8.8.8.8',   // IPv4-mapped
            '::7f00:1',                             // IPv4-compatible (deprecated)
            '64:ff9b::7f00:1', '64:ff9b::a00:1',    // NAT64 -> 127.0.0.1 / 10.0.0.1
            '64:ff9b:1::1',                         // local-use NAT64
            '100::1',                               // discard-only
            '2001::1',                              // Teredo
            '2001:2::1',                            // benchmarking
            '2001:db8::1',                          // documentation
            '2002:7f00:1::1', '2002:a00:1::1',      // 6to4 -> 127.0.0.1 / 10.0.0.1
            '3fff::1',                              // documentation
            '5f00::1',                              // SRv6 SIDs
            'fc00::1', 'fd12:3456:789a::1',         // unique local
            'fe80::1',                              // link-local
            'fec0::1',                              // site-local (deprecated)
            'ff02::1',                              // multicast
        ]);
    }

    public static function publicIPv6(): array
    {
        return array_map(fn($ip) => [$ip], [
            '2606:4700:4700::1111',
            '2001:4860:4860::8888',
            '2a00:1450:4001:81b::200e',
            '2001:200::1',      // just past 2001::/23
            '2003::1',          // just past 2002::/16
        ]);
    }

    public static function notAnIp(): array
    {
        return [
            [null], [''], [false], [123], ['example.com'], ['localhost'],
            ['8.8.8.8 '], [' 8.8.8.8'], ['8.8.8.8/32'], ['8.8.8'], ['256.1.1.1'],
            ['[2606:4700:4700::1111]'], ['fe80::1%eth0'],
        ];
    }

    #[DataProvider('nonPublicIPv4')]
    public function testNonPublicIPv4IsRejected(string $ip): void
    {
        $this->assertFalse(is_public_ipv4($ip), "$ip must not count as public");
        $this->assertFalse(is_public_ipv6($ip));
    }

    #[DataProvider('publicIPv4')]
    public function testPublicIPv4IsAccepted(string $ip): void
    {
        $this->assertTrue(is_public_ipv4($ip), "$ip should count as public");
        $this->assertFalse(is_public_ipv6($ip));
    }

    #[DataProvider('nonPublicIPv6')]
    public function testNonPublicIPv6IsRejected(string $ip): void
    {
        $this->assertFalse(is_public_ipv6($ip), "$ip must not count as public");
        $this->assertFalse(is_public_ipv4($ip));
    }

    #[DataProvider('publicIPv6')]
    public function testPublicIPv6IsAccepted(string $ip): void
    {
        $this->assertTrue(is_public_ipv6($ip), "$ip should count as public");
        $this->assertFalse(is_public_ipv4($ip));
    }

    #[DataProvider('notAnIp')]
    public function testNonIpInputIsRejected($value): void
    {
        $this->assertFalse(is_public_ipv4($value));
        $this->assertFalse(is_public_ipv6($value));
    }

    // the advisory's reproduction: a literal CGNAT address, no DNS or redirect involved
    public function testFetchRefusesSharedAddressSpace(): void
    {
        $result = fetchPublicUrl('http://100.64.0.2/text');
        $this->assertFalse($result['ok']);
        $this->assertSame('Private IP range', $result['error']);
        $this->assertNull($result['body']);
    }

    public function testFetchRefusesOtherNonPublicLiterals(): void
    {
        foreach (['http://127.0.0.1/', 'http://169.254.169.254/latest/meta-data/', 'http://198.18.0.1/', 'http://192.0.0.8/', 'http://[::1]/'] as $url) {
            $result = fetchPublicUrl($url);
            $this->assertFalse($result['ok'], $url);
            $this->assertSame('Private IP range', $result['error'], $url);
        }
    }
}
