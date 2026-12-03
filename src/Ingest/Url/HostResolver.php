<?php

namespace Folklore\Mediatheque\Ingest\Url;

/**
 * The addresses of a host name, from DNS: its A and AAAA records.
 *
 * The downloader resolves a host once, checks every address, and connects
 * to the one it checked (docs/decisions/0032). Bind another resolver in the
 * container to resolve names differently, or in tests.
 *
 * @internal
 */
class HostResolver
{
    /**
     * @return list<string> IPv4 addresses first, then IPv6; empty when the name doesn't resolve
     */
    public function resolve(string $host): array
    {
        $v4 = [];
        $v6 = [];

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            if (isset($record['ip']) && is_string($record['ip'])) {
                $v4[] = $record['ip'];
            } elseif (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $v6[] = $record['ipv6'];
            }
        }

        if ($v4 === [] && $v6 === []) {
            $v4 = @gethostbynamel($host) ?: [];
        }

        return array_values(array_unique([...$v4, ...$v6]));
    }
}
