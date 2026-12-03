<?php

namespace Folklore\Mediatheque\Ingest\Url;

use Folklore\Mediatheque\Enums\RejectionReason;
use Folklore\Mediatheque\Exceptions\FileRejected;

/**
 * The SSRF guard of URL imports (docs/decisions/0032). A URL is accepted
 * when:
 *
 * - its scheme is `https`, or `http` when the policy allows it;
 * - it has no user name or password, and no port but its scheme's;
 * - its host is a host name, without a trailing dot, or an IP address in
 *   its canonical form: an
 *   IPv4 address in decimal, octal or hexadecimal (`2130706433`,
 *   `0x7f000001`, `0177.0.0.1`, `127.1`) is refused, whatever it points to;
 * - it has no backslash, space, control or non-ASCII character, which
 *   parse_url() and curl could read as different hosts;
 * - its host is one of the policy's hosts, or their subdomains, when it has
 *   a list;
 * - every address the host resolves to is public (PublicAddress). The
 *   download then connects to the first one, so a second resolution can't
 *   point it elsewhere.
 *
 * The target's URL, the one requested, is rebuilt from the checked scheme,
 * host, path and query.
 *
 * @internal
 */
class UrlGuard
{
    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @throws FileRejected
     */
    public function check(string $url, UrlPolicy $policy): Target
    {
        [$scheme, $host, $literal, $isIp, $port, $request] = self::parse($url, $policy);

        $addresses = $isIp ? [$literal] : $this->resolver->resolve($host);
        if ($addresses === []) {
            throw FileRejected::because(RejectionReason::Unreadable, sprintf('The host of "%s" can\'t be resolved.', $url));
        }

        self::checkAddresses($url, $addresses);

        return new Target($request, $host, $port, $addresses[0], pinned: ! $isIp);
    }

    /**
     * Check a URL with every rule that doesn't need DNS: its scheme, its
     * credentials, its port, the form of its host, the policy's hosts, and
     * its address when its host is an IP address. `Mediatheque::fake()`
     * checks URLs this way.
     *
     * @throws FileRejected
     */
    public static function checkWithoutResolving(string $url, UrlPolicy $policy): void
    {
        [, , $literal, $isIp] = self::parse($url, $policy);

        if ($isIp) {
            self::checkAddresses($url, [$literal]);
        }
    }

    /**
     * @param  list<string>  $addresses
     *
     * @throws FileRejected
     */
    private static function checkAddresses(string $url, array $addresses): void
    {
        foreach ($addresses as $address) {
            if (! PublicAddress::isPublic($address)) {
                throw self::forbidden($url, sprintf('points to %s, which is not a public address', $address));
            }
        }
    }

    /**
     * The checked parts of a URL: its scheme, host, host without brackets,
     * whether that is an IP address, port, and the URL to request, rebuilt
     * from them.
     *
     * @return array{string, string, string, bool, int, string}
     *
     * @throws FileRejected
     */
    private static function parse(string $url, UrlPolicy $policy): array
    {
        // Characters that parsers read differently (PHP's parse_url() and
        // curl): the host checked must be the host curl connects to
        if (preg_match('/[\x00-\x20\x7F-\xFF\\\\]/', $url) === 1) {
            throw self::forbidden($url, 'contains a backslash, a space, a control character or a non-ASCII character');
        }

        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw self::forbidden($url, 'is not a valid URL');
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && ! ($scheme === 'http' && $policy->allowHttp)) {
            throw self::forbidden($url, $policy->allowHttp ? 'is not an http or https URL' : 'is not an https URL');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw self::forbidden($url, 'has credentials');
        }

        $default = $scheme === 'https' ? 443 : 80;
        if (isset($parts['port']) && $parts['port'] !== $default) {
            throw self::forbidden($url, sprintf('uses the port %d', $parts['port']));
        }

        $host = strtolower($parts['host']);
        $literal = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
        $isIp = filter_var($literal, FILTER_VALIDATE_IP) !== false;

        if (! $isIp && ! self::isHostName($host)) {
            throw self::forbidden($url, 'has a host that is neither a host name nor an IP address in its usual form');
        }

        if (! $policy->allowsHost($literal)) {
            throw self::forbidden($url, 'is not on one of the hosts this application downloads from');
        }

        // The URL requested is rebuilt from the checked parts, without
        // credentials or fragment, never the string received
        $request = $scheme.'://'.$host.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        return [$scheme, $host, $literal, $isIp, $default, $request];
    }

    /**
     * A DNS name whose last label starts with a letter: a top-level domain
     * is never numeric, so a host such as `2130706433` or `0x7f000001` can't
     * be read as an address by the resolver or by curl.
     */
    private static function isHostName(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return false;
        }

        $labels = explode('.', $host);

        return preg_match('/^[a-z]/', (string) end($labels)) === 1;
    }

    private static function forbidden(string $url, string $why): FileRejected
    {
        return FileRejected::because(RejectionReason::ForbiddenUrl, sprintf('The URL "%s" %s.', $url, $why));
    }
}
