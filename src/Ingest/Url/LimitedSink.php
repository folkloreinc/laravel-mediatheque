<?php

namespace Folklore\Mediatheque\Ingest\Url;

use Closure;
use GuzzleHttp\Psr7\LazyOpenStream;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/**
 * The file a URL import is written to, which takes no more than a number
 * of bytes (docs/decisions/0032).
 *
 * Once a write would go past the limit, it writes nothing and returns 0:
 * curl, given fewer bytes written than it received, aborts the transfer
 * at once. An exception thrown from a curl callback would only surface once
 * the transfer ends, which for an endless body is never.
 *
 * @internal
 */
final class LimitedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    private int $written = 0;

    /**
     * @param  Closure(): void  $exceeded  Called once the limit is reached
     */
    public function __construct(
        string $path,
        private readonly int $limit,
        private readonly Closure $exceeded,
    ) {
        // Opened when the first byte arrives, as Guzzle does with a path
        $this->stream = new LazyOpenStream($path, 'w+');
    }

    public function write(string $string): int
    {
        if ($this->written + strlen($string) > $this->limit) {
            ($this->exceeded)();

            return 0;
        }

        $written = $this->stream->write($string);
        $this->written += $written;

        return $written;
    }
}
