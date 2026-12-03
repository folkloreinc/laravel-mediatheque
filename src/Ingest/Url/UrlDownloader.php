<?php

namespace Folklore\Mediatheque\Ingest\Url;

use Closure;
use Folklore\Mediatheque\Enums\RejectionReason;
use Folklore\Mediatheque\Exceptions\FileRejected;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Downloads the file of a URL import to a local path, behind the guard
 * (docs/decisions/0032), with Laravel's HTTP client, so tests fake it with
 * `Http::fake()`.
 *
 * - Every URL, the first and each redirect's, is checked by the guard, and
 *   the connection is pinned to the address the guard checked: the client's
 *   last handler (PinnedConnection) hands the request to curl with
 *   `CURLOPT_RESOLVE`, whatever handler, options or middleware the
 *   application gave Laravel's client. A DNS answer that changes between
 *   the check and the connection can't send it elsewhere.
 * - Redirects are followed by the downloader, not by the client, up to the
 *   policy's number.
 * - The size is checked against the limit while the file is read: from the
 *   `Content-Length` header, and as bytes arrive, so a larger file is not
 *   downloaded whole.
 * - The whole download has the policy's timeout, and each connection its
 *   connection timeout.
 *
 * @internal
 */
class UrlDownloader
{
    private const array REDIRECTS = [301, 302, 303, 307, 308];

    /** @var (Closure(RequestInterface, array<string, mixed>): PromiseInterface)|null */
    private readonly ?Closure $curl;

    /**
     * @param  (Closure(RequestInterface, array<string, mixed>): PromiseInterface)|null  $curl  The handler that connects; Guzzle's curl handler by default
     */
    public function __construct(
        private readonly UrlGuard $guard,
        private readonly Http $http,
        ?Closure $curl = null,
    ) {
        $this->curl = $curl;
    }

    /**
     * Download a URL to a local path, and return its size.
     *
     * @param  int|null  $maxSize  Bytes; null for no limit
     *
     * @throws FileRejected
     */
    public function download(string $url, UrlPolicy $policy, ?int $maxSize, string $path): int
    {
        $current = $url;
        $deadline = microtime(true) + $policy->timeout;

        for ($redirects = 0; ; $redirects++) {
            $target = $this->guard->check($current, $policy);
            $remaining = (int) ceil($deadline - microtime(true));
            if ($remaining < 1) {
                throw self::unreadable($url, 'took longer than '.$policy->timeout.' seconds');
            }

            $response = $this->transfer($target, $policy, $maxSize, $path, $remaining, $url);

            $location = $response->header('Location');
            if (in_array($response->status(), self::REDIRECTS, true) && $location !== '') {
                if ($redirects >= $policy->redirects) {
                    throw FileRejected::because(RejectionReason::ForbiddenUrl, sprintf(
                        'The URL "%s" redirects more than %d times.',
                        $url,
                        $policy->redirects,
                    ));
                }

                $current = self::resolveLocation($target->url, $location);

                continue;
            }

            if (! $response->successful()) {
                throw new UrlUnreadable(sprintf('The URL "%s" answered with the status %d.', $url, $response->status()), $response->status());
            }

            $length = $response->header('Content-Length');
            clearstatcache(true, $path);
            $size = is_file($path) ? (int) filesize($path) : 0;
            if ($maxSize !== null && (self::exceeds($length, $maxSize) || $size > $maxSize)) {
                throw self::tooLarge($url, $maxSize);
            }

            return $size;
        }
    }

    /**
     * The options of the request to a checked URL.
     *
     * @param  (callable(): void)|null  $tooLarge  Called before the transfer is aborted for its size
     * @return array<string, mixed>
     */
    public function options(Target $target, UrlPolicy $policy, int $timeout, ?int $maxSize, string $path, ?callable $tooLarge = null): array
    {
        $abort = function () use ($tooLarge): void {
            if ($tooLarge !== null) {
                $tooLarge();
            }

            throw new RuntimeException('The file is larger than the size ingest accepts.');
        };

        // Guzzle 8 only lets a few curl options through: CURLOPT_RESOLVE is one
        $curl = $target->pinned ? [CURLOPT_RESOLVE => [$target->resolveEntry()]] : null;

        return array_filter([
            'allow_redirects' => false,
            'decode_content' => false,
            'headers' => ['Accept-Encoding' => 'identity'],
            'proxy' => '',
            'timeout' => $timeout,
            'connect_timeout' => min($policy->connectTimeout, $timeout),
            'sink' => $path,
            'curl' => $curl,
            'on_headers' => $maxSize === null ? null : function (ResponseInterface $response) use ($maxSize, $abort): void {
                if (self::exceeds($response->getHeaderLine('Content-Length'), $maxSize)) {
                    $abort();
                }
            },
        ], fn (mixed $option) => $option !== null);
    }

    /**
     * Request a URL the guard checked, pinned to its address, into a local
     * path. The response of a redirect is returned, not followed.
     *
     * @param  int|null  $maxSize  Bytes; null for no limit
     * @param  int  $timeout  Seconds the request may take
     * @param  string|null  $url  The URL to name in a rejection; the target's by default
     *
     * @throws FileRejected
     * @throws RuntimeException When the connection can't be pinned
     *
     * @internal
     */
    public function transfer(Target $target, UrlPolicy $policy, ?int $maxSize, string $path, int $timeout, ?string $url = null): Response
    {
        $url ??= $target->url;
        $request = $this->http->withOptions([]);
        if (array_key_exists('handler', $request->getOptions())) {
            throw new RuntimeException('URL imports can\'t run with a "handler" in the HTTP client\'s options: it would replace the handler that pins each connection to the address the guard checked.');
        }

        // A redirect's body never stays in the file: Guzzle opens the sink only
        // once a body arrives, so an empty final response wouldn't replace it
        file_put_contents($path, '');
        $tooLarge = false;

        try {
            return $request
                ->withOptions($this->options($target, $policy, $timeout, $maxSize, $path, function () use (&$tooLarge) {
                    $tooLarge = true;
                }))
                ->setHandler(new PinnedConnection($target, $this->curl(), $maxSize, function () use (&$tooLarge) {
                    $tooLarge = true;
                }))
                ->get($target->url);
        } catch (FileRejected $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($tooLarge) {
                throw self::tooLarge($url, (int) $maxSize);
            }

            throw self::unreadable($url, str_contains($exception->getMessage(), 'cURL error 28')
                ? 'took longer than '.$policy->timeout.' seconds'
                : 'can\'t be downloaded: '.$exception->getMessage());
        }
    }

    /**
     * The handler that connects: curl, the only one that connects to the
     * address the guard checked.
     *
     * @return Closure(RequestInterface, array<string, mixed>): PromiseInterface
     */
    private function curl(): Closure
    {
        if ($this->curl !== null) {
            return $this->curl;
        }

        if (! function_exists('curl_init') || ! function_exists('curl_exec')) {
            throw new RuntimeException('URL imports need the curl extension, which pins each connection to the address the SSRF guard checked.');
        }

        return (new CurlHandler)->__invoke(...);
    }

    private static function exceeds(string $length, int $maxSize): bool
    {
        return ctype_digit($length) && (strlen($length) > 18 || (int) $length > $maxSize);
    }

    /**
     * The absolute URL of a redirect's `Location`, relative to the URL that
     * answered it (RFC 3986).
     */
    public static function resolveLocation(string $base, string $location): string
    {
        return (string) UriResolver::resolve(new Uri($base), new Uri($location));
    }

    private static function tooLarge(string $url, int $maxSize): FileRejected
    {
        return FileRejected::because(RejectionReason::TooLarge, sprintf('The file of "%s" is larger than %d bytes, the largest file a URL import may download.', $url, $maxSize));
    }

    private static function unreadable(string $url, string $why): UrlUnreadable
    {
        return new UrlUnreadable(sprintf('The URL "%s" %s.', $url, $why));
    }
}
