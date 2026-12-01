<?php

namespace Folklore\Mediatheque\Ingest\Url;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * The last handler of a URL import's HTTP client, where the connection is
 * made (docs/decisions/0032). Whatever options and middleware the
 * application gave the client, it:
 *
 * - sends the request only to the checked target's scheme, host and port;
 * - sets the connection options itself: curl's `CURLOPT_RESOLVE` to the
 *   address the guard checked, no other curl option, no proxy, no redirect
 *   and no streaming;
 * - writes the body to a sink that stops the transfer at the size limit
 *   (LimitedSink);
 * - passes the request to curl, never to a handler that resolves the host
 *   again.
 *
 * @internal
 */
final readonly class PinnedConnection
{
    /**
     * @param  Closure(RequestInterface, array<string, mixed>): PromiseInterface  $curl  The curl handler
     * @param  int|null  $maxSize  Bytes; null for no limit
     * @param  (Closure(): void)|null  $tooLarge  Called when the body reaches the limit
     */
    public function __construct(
        private Target $target,
        private Closure $curl,
        private ?int $maxSize = null,
        private ?Closure $tooLarge = null,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $uri = $request->getUri();
        $scheme = strtolower((string) parse_url($this->target->url, PHP_URL_SCHEME));
        $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

        if (strtolower($uri->getScheme()) !== $scheme || strtolower($uri->getHost()) !== $this->target->host || $port !== $this->target->port) {
            return Create::rejectionFor(new RuntimeException(sprintf(
                'The request was changed to %s://%s:%d after the URL was checked; it is only sent to %s.',
                $uri->getScheme(),
                $uri->getHost(),
                $port,
                $this->target->url,
            )));
        }

        $options['curl'] = $this->target->pinned ? [CURLOPT_RESOLVE => [$this->target->resolveEntry()]] : [];
        $options['proxy'] = '';
        $options['allow_redirects'] = false;
        $options['stream'] = false;
        unset($options['force_ip_resolve']);

        if ($this->maxSize !== null && isset($options['sink']) && is_string($options['sink'])) {
            $options['sink'] = new LimitedSink($options['sink'], $this->maxSize, $this->tooLarge ?? fn () => null);
        }

        return ($this->curl)($request, $options);
    }
}
