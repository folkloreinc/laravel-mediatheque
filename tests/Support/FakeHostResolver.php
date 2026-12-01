<?php

namespace Folklore\Mediatheque\Tests\Support;

use Folklore\Mediatheque\Ingest\Url\HostResolver;

/**
 * Host names resolved from a table, without DNS.
 */
class FakeHostResolver extends HostResolver
{
    /** @var list<string> */
    public array $resolved = [];

    /**
     * @param  array<string, list<string>>  $hosts
     */
    public function __construct(public array $hosts = []) {}

    public function resolve(string $host): array
    {
        $this->resolved[] = $host;

        return $this->hosts[$host] ?? [];
    }
}
