<?php

namespace Folklore\Mediatheque\Ingest\Url;

/**
 * Whether an IP address is one a URL import may connect to: a globally
 * routable unicast address (docs/decisions/0032).
 *
 * Private, loopback, link-local, shared (CGNAT), documentation, benchmark,
 * multicast and reserved ranges are refused, in IPv4 and IPv6, and so are
 * IPv6 addresses that embed an IPv4 one (mapped, 6to4, Teredo), unless the
 * IPv4 address of NAT64 is public. PHP's `FILTER_FLAG_GLOBAL_RANGE` is
 * checked too, and the list below covers what it lets through.
 *
 * @internal
 */
final class PublicAddress
{
    /**
     * @var list<string>
     */
    private const array BLOCKED = [
        // IPv4
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        // IPv6
        '::/96',
        '::ffff:0:0/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        '3fff::/20',
        '5f00::/16',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    /** NAT64: the IPv4 address in its last 32 bits is checked. */
    private const string NAT64 = '64:ff9b::/96';

    public static function isPublic(string $ip): bool
    {
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return false;
        }

        if (strlen($binary) === 16 && self::matches($binary, self::NAT64)) {
            $embedded = inet_ntop(substr($binary, 12));

            return $embedded !== false && self::isPublic($embedded);
        }

        foreach (self::BLOCKED as $range) {
            if (self::matches($binary, $range)) {
                return false;
            }
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    private static function matches(string $binary, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $range = (string) inet_pton($network);

        if (strlen($range) !== strlen($binary)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (strncmp($binary, $range, $bytes) !== 0) {
            return false;
        }

        $remaining = $bits % 8;
        if ($remaining === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($binary[$bytes]) & $mask) === (ord($range[$bytes]) & $mask);
    }
}
