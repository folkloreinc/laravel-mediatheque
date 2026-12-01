<?php

namespace Folklore\Mediatheque\Ingest\Url;

use Folklore\Mediatheque\Enums\RejectionReason;
use Folklore\Mediatheque\Exceptions\FileRejected;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Downloads the file of a URL import to a local path, behind the guard
 * (docs/decisions/0032), with Laravel's HTTP client, so tests fake it with
 * `Http::fake()`.
 *
 * - Every URL, the first and each redirect's, is checked by the guard, and
 *   the connection is pinned to the address the guard checked, with curl's
 *   `CURLOPT_RESOLVE`: a DNS answer that changes between the check and the
 *   connection (DNS rebinding) can't send it elsewhere.
 * - Redirects are followed by the downloader, not by the client, up to the
 *   policy's number.
 * - The size is checked against the largest size ingest accepts while the
 *   file is read: from the `Content-Length` header, and as bytes arrive, so
 *   a larger file is not downloaded whole.
 * - The whole download has the policy's timeout.
 */
class UrlDownloader
{
    private const array REDIRECTS = [301, 302, 303, 307, 308];

    public function __construct(
        private readonly UrlGuard $guard,
        private readonly Http $http,
    ) {}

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

            $response = $this->request($url, $target, $policy, $remaining, $maxSize, $path);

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
                throw self::unreadable($url, sprintf('answered with the status %d', $response->status()));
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
            'progress' => $maxSize === null ? null : function (mixed $total, mixed $downloaded) use ($maxSize, $abort): void {
                if ((is_int($total) && $total > $maxSize) || (is_int($downloaded) && $downloaded > $maxSize)) {
                    $abort();
                }
            },
        ], fn (mixed $option) => $option !== null);
    }

    private function request(string $url, Target $target, UrlPolicy $policy, int $timeout, ?int $maxSize, string $path): Response
    {
        if (! extension_loaded('curl')) {
            throw new RuntimeException('URL imports need the curl extension, which pins each connection to the address the SSRF guard checked.');
        }

        // A redirect's body never stays in the file: Guzzle opens the sink only
        // once a body arrives, so an empty final response wouldn't replace it
        file_put_contents($path, '');
        $tooLarge = false;

        try {
            return $this->http
                ->withOptions($this->options($target, $policy, $timeout, $maxSize, $path, function () use (&$tooLarge) {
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
        return FileRejected::because(RejectionReason::TooLarge, sprintf('The file of "%s" is larger than %d bytes, the largest file ingest accepts.', $url, $maxSize));
    }

    private static function unreadable(string $url, string $why): FileRejected
    {
        return FileRejected::because(RejectionReason::Unreadable, sprintf('The URL "%s" %s.', $url, $why));
    }
}
