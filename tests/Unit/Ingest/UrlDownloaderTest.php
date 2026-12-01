<?php

namespace Folklore\Mediatheque\Tests\Unit\Ingest;

use ArrayObject;
use Folklore\Mediatheque\Ingest\Url\HostResolver;
use Folklore\Mediatheque\Ingest\Url\LimitedSink;
use Folklore\Mediatheque\Ingest\Url\Target;
use Folklore\Mediatheque\Ingest\Url\UrlDownloader;
use Folklore\Mediatheque\Ingest\Url\UrlGuard;
use Folklore\Mediatheque\Ingest\Url\UrlPolicy;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The options each request of a URL import is sent with: what pins it to
 * the checked address and stops it at the size limit, which a faked client
 * doesn't run (docs/decisions/0032).
 */
#[RequiresPhpExtension('curl')]
class UrlDownloaderTest extends TestCase
{
    private function downloader(): UrlDownloader
    {
        return new UrlDownloader(new UrlGuard(new HostResolver), new Factory);
    }

    /**
     * @return array<string, mixed>
     */
    private function options(Target $target, ?int $maxSize = 1000, ?callable $tooLarge = null): array
    {
        return $this->downloader()->options($target, new UrlPolicy(timeout: 60, connectTimeout: 5), 42, $maxSize, '/tmp/download', $tooLarge);
    }

    #[Test]
    public function the_connection_is_pinned_to_the_checked_address(): void
    {
        $options = $this->options(new Target('https://cdn.example.com/clip.mp4', 'cdn.example.com', 443, '93.184.216.34'));

        $this->assertIsArray($options['curl']);
        $this->assertSame(['cdn.example.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame([CURLOPT_RESOLVE], array_keys($options['curl']));
        $this->assertFalse($options['allow_redirects']);
        $this->assertFalse($options['decode_content']);
        $this->assertSame('', $options['proxy']);
        $this->assertSame([42, 5, '/tmp/download'], [$options['timeout'], $options['connect_timeout'], $options['sink']]);
    }

    #[Test]
    public function an_ipv6_address_is_pinned_in_brackets(): void
    {
        $options = $this->options(new Target('https://v6.example.com/clip.mp4', 'v6.example.com', 443, '2606:4700::1111'));

        $this->assertIsArray($options['curl']);
        $this->assertSame(['v6.example.com:443:[2606:4700::1111]'], $options['curl'][CURLOPT_RESOLVE]);
    }

    #[Test]
    public function an_ip_address_needs_no_pin(): void
    {
        $options = $this->options(new Target('https://93.184.216.34/clip.mp4', '93.184.216.34', 443, '93.184.216.34', pinned: false));

        $this->assertArrayNotHasKey('curl', $options);
    }

    #[Test]
    public function without_a_limit_nothing_checks_the_size(): void
    {
        $options = $this->options(new Target('https://cdn.example.com/clip.mp4', 'cdn.example.com', 443, '93.184.216.34'), null);

        $this->assertArrayNotHasKey('on_headers', $options);
    }

    #[Test]
    public function the_headers_stop_a_file_announced_too_large(): void
    {
        $flagged = new ArrayObject;
        $options = $this->options(new Target('https://cdn.example.com/clip.mp4', 'cdn.example.com', 443, '93.184.216.34'), 1000, function () use ($flagged) {
            $flagged->append(true);
        });
        $this->assertIsCallable($options['on_headers']);

        $options['on_headers'](new Response(200, ['Content-Length' => '1000']));
        $options['on_headers'](new Response(200));
        $this->assertCount(0, $flagged);

        try {
            $options['on_headers'](new Response(200, ['Content-Length' => '1001']));
            $this->fail('The download was not stopped.');
        } catch (RuntimeException) {
            $this->assertCount(1, $flagged);
        }
    }

    #[Test]
    public function the_sink_refuses_bytes_past_the_limit(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'mediatheque-sink-');
        $flagged = new ArrayObject;
        $sink = new LimitedSink($path, 10, function () use ($flagged) {
            $flagged->append(true);
        });

        $this->assertSame(6, $sink->write('123456'));
        $this->assertSame(4, $sink->write('7890'));
        $this->assertCount(0, $flagged);
        $this->assertSame(0, $sink->write('1'), 'curl aborts a transfer whose write returns fewer bytes.');
        $this->assertCount(1, $flagged);
        $sink->close();
        $this->assertSame('1234567890', file_get_contents($path));
        unlink($path);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function locations(): iterable
    {
        yield 'absolute' => ['https://a.example.com/x/y', 'https://b.example.com/z', 'https://b.example.com/z'];
        yield 'scheme-relative' => ['https://a.example.com/x/y', '//b.example.com/z', 'https://b.example.com/z'];
        yield 'root-relative' => ['https://a.example.com/x/y', '/z?q=1', 'https://a.example.com/z?q=1'];
        yield 'relative' => ['https://a.example.com/x/y', 'z', 'https://a.example.com/x/z'];
        yield 'parent' => ['https://a.example.com/x/y/w', '../z', 'https://a.example.com/x/z'];
    }

    #[Test]
    #[DataProvider('locations')]
    public function a_location_is_resolved_against_the_url_that_answered(string $base, string $location, string $expected): void
    {
        $this->assertSame($expected, UrlDownloader::resolveLocation($base, $location));
    }
}
