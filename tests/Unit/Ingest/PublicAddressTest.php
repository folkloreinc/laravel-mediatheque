<?php

namespace Folklore\Mediatheque\Tests\Unit\Ingest;

use Folklore\Mediatheque\Ingest\Url\PublicAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PublicAddressTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function publicAddresses(): iterable
    {
        yield 'IPv4' => ['93.184.216.34'];
        yield 'IPv4 DNS' => ['8.8.8.8'];
        yield 'IPv6' => ['2606:4700:4700::1111'];
        yield 'NAT64 of a public IPv4' => ['64:ff9b::808:808'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedAddresses(): iterable
    {
        yield 'this network' => ['0.0.0.0'];
        yield 'private 10/8' => ['10.1.2.3'];
        yield 'private 172.16/12' => ['172.20.0.1'];
        yield 'private 192.168/16' => ['192.168.1.1'];
        yield 'shared CGNAT' => ['100.64.0.1'];
        yield 'loopback' => ['127.0.0.1'];
        yield 'loopback range' => ['127.255.0.9'];
        yield 'link-local, cloud metadata' => ['169.254.169.254'];
        yield 'IETF protocol assignments' => ['192.0.0.8'];
        yield 'documentation' => ['203.0.113.7'];
        yield 'benchmarking' => ['198.18.0.1'];
        yield 'multicast' => ['224.0.0.1'];
        yield 'reserved' => ['240.0.0.1'];
        yield 'broadcast' => ['255.255.255.255'];
        yield 'IPv6 unspecified' => ['::'];
        yield 'IPv6 loopback' => ['::1'];
        yield 'IPv6 unique local' => ['fd00::1'];
        yield 'IPv6 link-local' => ['fe80::1'];
        yield 'IPv6 site-local' => ['fec0::1'];
        yield 'IPv6 multicast' => ['ff02::1'];
        yield 'IPv6 documentation' => ['2001:db8::1'];
        yield 'IPv4-mapped loopback' => ['::ffff:127.0.0.1'];
        yield 'IPv4-mapped loopback in hexadecimal' => ['::ffff:7f00:1'];
        yield 'IPv4-mapped loopback in full' => ['0:0:0:0:0:ffff:7f00:0001'];
        yield 'IPv4-mapped private' => ['::ffff:10.0.0.1'];
        yield 'IPv4-mapped metadata endpoint' => ['::ffff:169.254.169.254'];
        yield 'IPv4-mapped metadata endpoint in hexadecimal' => ['::ffff:a9fe:a9fe'];
        yield 'IPv4-mapped public' => ['::ffff:93.184.216.34'];
        yield 'IPv6 metadata endpoint' => ['fd00:ec2::254'];
        yield 'IPv6 link-local with a zone' => ['fe80::1%en0'];
        yield 'IPv4 with leading zeros' => ['127.000.000.001'];
        yield 'hexadecimal IPv4' => ['0x7f000001'];
        yield 'decimal metadata endpoint' => ['2852039166'];
        yield 'IPv4-compatible loopback' => ['::127.0.0.1'];
        yield '6to4 of loopback' => ['2002:7f00:1::1'];
        yield 'Teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2'];
        yield 'NAT64 of loopback' => ['64:ff9b::7f00:1'];
        yield 'NAT64 of the metadata endpoint' => ['64:ff9b::a9fe:a9fe'];
        yield 'local-use NAT64' => ['64:ff9b:1::1'];
        yield 'not an address' => ['example.com'];
        yield 'decimal' => ['2130706433'];
    }

    #[Test]
    #[DataProvider('publicAddresses')]
    public function it_accepts_public_addresses(string $ip): void
    {
        $this->assertTrue(PublicAddress::isPublic($ip));
    }

    #[Test]
    #[DataProvider('refusedAddresses')]
    public function it_refuses_other_addresses(string $ip): void
    {
        $this->assertFalse(PublicAddress::isPublic($ip));
    }
}
