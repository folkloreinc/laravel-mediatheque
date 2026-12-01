<?php

namespace Folklore\Mediatheque\Ingest\Url;

/**
 * A URL that the guard accepted, with the address it was checked at: the
 * download connects to this address, never to another resolution of the
 * host. A URL whose host is an IP address needs no pin.
 *
 * @internal
 */
final readonly class Target
{
    /**
     * @param  string  $url  The URL to request, rebuilt from the parts the guard checked
     */
    public function __construct(
        public string $url,
        public string $host,
        public int $port,
        public string $address,
        public bool $pinned = true,
    ) {}

    /**
     * The entry of curl's `CURLOPT_RESOLVE` that pins the host to its
     * address.
     */
    public function resolveEntry(): string
    {
        $address = str_contains($this->address, ':') ? '['.$this->address.']' : $this->address;

        return sprintf('%s:%d:%s', $this->host, $this->port, $address);
    }
}
