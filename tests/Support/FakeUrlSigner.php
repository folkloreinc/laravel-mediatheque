<?php

namespace Folklore\Mediatheque\Tests\Support;

use DateTimeInterface;
use Folklore\Mediatheque\Contracts\UrlSigner;

/**
 * A CDN's signer, as an application writes one (#129): it adds the
 * expiration, the `Content-Disposition` it is asked for, and a signature of
 * the rest.
 */
class FakeUrlSigner implements UrlSigner
{
    public const string KEY = 'cdn-secret';

    /**
     * @var list<array{url: string, expiration: int, contentDisposition: string|null}>
     */
    public array $signed = [];

    public function sign(string $url, DateTimeInterface $expiration, ?string $contentDisposition = null): string
    {
        $this->signed[] = ['url' => $url, 'expiration' => $expiration->getTimestamp(), 'contentDisposition' => $contentDisposition];

        $query = ['expires' => $expiration->getTimestamp()];
        if ($contentDisposition !== null) {
            $query['disposition'] = $contentDisposition;
        }
        $unsigned = $url.(str_contains($url, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $unsigned.'&token='.hash_hmac('sha256', $unsigned, self::KEY);
    }
}
