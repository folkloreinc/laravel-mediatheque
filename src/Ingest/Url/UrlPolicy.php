<?php

namespace Folklore\Mediatheque\Ingest\Url;

use InvalidArgumentException;

/**
 * What a URL import may download (docs/decisions/0032), from
 * `mediatheque.ingest.urls`, with the hosts of a `Source::url()` call.
 */
final readonly class UrlPolicy
{
    /**
     * @param  list<string>|null  $hosts  The hosts it may download from, with their subdomains; null for any public host
     * @param  bool  $allowHttp  Whether plain `http` URLs are allowed, besides `https`
     * @param  int  $redirects  The redirects followed, each checked as the first URL; 0 to follow none
     * @param  int  $timeout  Seconds the whole download, redirects included, may take
     * @param  int  $connectTimeout  Seconds a connection may take
     */
    public function __construct(
        public ?array $hosts = null,
        public bool $allowHttp = false,
        public int $redirects = 3,
        public int $timeout = 120,
        public int $connectTimeout = 10,
    ) {
        if ($redirects < 0 || $timeout < 1 || $connectTimeout < 1) {
            throw new InvalidArgumentException('A URL policy needs a positive number of redirects, a timeout and a connection timeout.');
        }
    }

    /**
     * The policy with another list of hosts; null keeps this one's.
     *
     * @param  list<string>|null  $hosts
     */
    public function withHosts(?array $hosts): self
    {
        return $hosts === null ? $this : new self($hosts, $this->allowHttp, $this->redirects, $this->timeout, $this->connectTimeout);
    }

    /**
     * Whether a host, in lower case, is one of the hosts, or one of their
     * subdomains. Every host is allowed without a list.
     */
    public function allowsHost(string $host): bool
    {
        if ($this->hosts === null) {
            return true;
        }

        foreach ($this->hosts as $allowed) {
            $allowed = strtolower(trim($allowed, ". \t\n\r\0\x0B[]"));
            if ($allowed !== '' && ($host === $allowed || str_ends_with($host, '.'.$allowed))) {
                return true;
            }
        }

        return false;
    }
}
