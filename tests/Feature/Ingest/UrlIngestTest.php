<?php

namespace Folklore\Mediatheque\Tests\Feature\Ingest;

use Folklore\Mediatheque\Enums\RejectionReason;
use Folklore\Mediatheque\Events\IngestRejected;
use Folklore\Mediatheque\Exceptions\FileRejected;
use Folklore\Mediatheque\Facades\Mediatheque;
use Folklore\Mediatheque\Ingest\Source;
use Folklore\Mediatheque\Ingest\Url\HostResolver;
use Folklore\Mediatheque\Jobs\ProbeMedia;
use Folklore\Mediatheque\Models\File;
use Folklore\Mediatheque\Models\Media;
use Folklore\Mediatheque\Tests\DatabaseTestCase;
use Folklore\Mediatheque\Tests\Support\FakeHostResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Ingest from a URL, behind the SSRF guard (docs/decisions/0032). The
 * HTTP client is faked, and host names resolve from a table: no test
 * touches the network.
 */
class UrlIngestTest extends DatabaseTestCase
{
    private FakeHostResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Bus::fake([ProbeMedia::class]);
        Http::preventStrayRequests();

        $this->resolver = new FakeHostResolver([
            'cdn.example.com' => ['93.184.216.34'],
            'files.cdn.example.com' => ['93.184.216.35'],
            'other.example.org' => ['93.184.216.36'],
            'v6.example.com' => ['2606:4700:4700::1111'],
            'internal.example.com' => ['10.0.0.5'],
            'metadata.example.com' => ['169.254.169.254'],
            'local6.example.com' => ['fd00::1'],
            'mixed.example.com' => ['93.184.216.34', '127.0.0.1'],
            'localhost' => ['127.0.0.1', '::1'],
        ]);
        app()->instance(HostResolver::class, $this->resolver);
    }

    private function video(): string
    {
        return (string) file_get_contents(self::fixturePath('media/test.mp4'));
    }

    private function rejection(Source $source): FileRejected
    {
        $before = [Media::query()->withTrashed()->count(), File::query()->count(), count(Storage::disk('public')->allFiles())];

        try {
            Mediatheque::ingest($source);
        } catch (FileRejected $exception) {
            $this->assertSame($before, [Media::query()->withTrashed()->count(), File::query()->count(), count(Storage::disk('public')->allFiles())]);

            return $exception;
        }

        $this->fail('The URL was not rejected.');
    }

    private function assertRejected(RejectionReason $reason, Source $source): FileRejected
    {
        $exception = $this->rejection($source);
        $this->assertSame($reason, $exception->reason, $exception->getMessage());

        return $exception;
    }

    #[Test]
    public function it_downloads_and_ingests_a_url(): void
    {
        Http::fake(['https://cdn.example.com/clips/clip.mp4' => Http::response($this->video(), 200, ['Content-Type' => 'text/plain'])]);

        $media = Mediatheque::ingest(Source::url('https://cdn.example.com/clips/clip.mp4'));

        $this->assertInstanceOf(Media::class, $media);
        $this->assertSame('video', $media->type());
        $original = $media->original();
        $this->assertInstanceOf(File::class, $original);
        $this->assertSame(['video/mp4', 49685, 'clip.mp4'], [$original->mime(), $original->size(), $original->name]);
        $this->assertSame(hash_file('sha256', self::fixturePath('media/test.mp4')), $original->checksum);
        Storage::disk('public')->assertExists((string) $original->path());
        Bus::assertDispatched(ProbeMedia::class);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://cdn.example.com/clips/clip.mp4' && $request->header('Accept-Encoding') === ['identity']);
        $this->assertSame(['cdn.example.com'], $this->resolver->resolved);
    }

    #[Test]
    public function it_downloads_from_an_ipv6_host_and_a_public_ip(): void
    {
        Http::fake(['*' => fn () => Http::response($this->video())]);

        $this->assertSame('video', Mediatheque::ingest(Source::url('https://v6.example.com/clip.mp4'))->type());
        $this->assertSame('video', Mediatheque::ingest(Source::url('https://93.184.216.34/clip.mp4'))->type());
        $this->assertSame('video', Mediatheque::ingest(Source::url('https://[2606:4700:4700::1111]:443/clip.mp4'))->type());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenUrls(): iterable
    {
        yield 'http' => ['http://cdn.example.com/clip.mp4'];
        yield 'credentials' => ['https://user:secret@cdn.example.com/clip.mp4'];
        yield 'user name' => ['https://user@cdn.example.com/clip.mp4'];
        yield 'custom port' => ['https://cdn.example.com:8443/clip.mp4'];
        yield 'http port on https' => ['https://cdn.example.com:80/clip.mp4'];
        yield 'private IPv4 host' => ['https://internal.example.com/clip.mp4'];
        yield 'metadata endpoint host' => ['https://metadata.example.com/latest/meta-data/'];
        yield 'private IPv6 host' => ['https://local6.example.com/clip.mp4'];
        yield 'one private address among others' => ['https://mixed.example.com/clip.mp4'];
        yield 'loopback IPv4' => ['https://127.0.0.1/clip.mp4'];
        yield 'metadata IPv4' => ['https://169.254.169.254/latest/meta-data/'];
        yield 'loopback IPv6' => ['https://[::1]/clip.mp4'];
        yield 'mapped IPv6' => ['https://[::ffff:127.0.0.1]/clip.mp4'];
        yield 'link-local IPv6' => ['https://[fe80::1]/clip.mp4'];
        yield 'decimal IPv4' => ['https://2130706433/clip.mp4'];
        yield 'hexadecimal IPv4' => ['https://0x7f000001/clip.mp4'];
        yield 'dotted hexadecimal IPv4' => ['https://0x7f.0.0.1/clip.mp4'];
        yield 'octal IPv4' => ['https://0177.0.0.1/clip.mp4'];
        yield 'short IPv4' => ['https://127.1/clip.mp4'];
        yield 'localhost' => ['https://localhost/clip.mp4'];
        yield 'trailing dot, which the pin would miss' => ['https://cdn.example.com./clip.mp4'];
        yield 'backslash before a full-width at sign' => ["https://cdn.example.com\\\u{FF20}127.0.0.1/clip.mp4"];
        yield 'IP, backslash, full-width at sign' => ["https://127.0.0.1\\\u{FF20}cdn.example.com/clip.mp4"];
        yield 'backslash before an at sign' => ['https://cdn.example.com\\@127.0.0.1/clip.mp4'];
        yield 'IP, backslash, at sign' => ['https://127.0.0.1\\@cdn.example.com/clip.mp4'];
        yield 'fragment with a full-width at sign' => ["https://cdn.example.com#\u{FF20}127.0.0.1/clip.mp4"];
        yield 'tab' => ["https://cdn.example.com/\tclip.mp4"];
        yield 'tab in the host' => ["https://cdn.exa\tmple.com/clip.mp4"];
        yield 'line feed' => ["https://cdn.example.com/clip.mp4\n"];
        yield 'carriage return in the host' => ["https://cdn.example.com\r.evil.test/clip.mp4"];
        yield 'space' => ['https://cdn.example.com /clip.mp4'];
        yield 'null byte' => ["https://cdn.example.com\0.evil.test/clip.mp4"];
        yield 'delete' => ["https://cdn.example.com\x7F/clip.mp4"];
        yield 'non-ASCII host' => ['https://cdn.exämple.com/clip.mp4'];
        yield 'non-ASCII dot' => ["https://cdn\u{3002}example\u{3002}com/clip.mp4"];
    }

    #[Test]
    #[DataProvider('forbiddenUrls')]
    public function the_guard_refuses_a_url(string $url): void
    {
        Event::fake([IngestRejected::class]);
        Http::fake();

        $exception = $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url($url));

        $this->assertStringContainsString($url, $exception->getMessage());
        Http::assertNothingSent();
        Event::assertDispatched(IngestRejected::class, fn (IngestRejected $event) => $event->reason === RejectionReason::ForbiddenUrl);
    }

    #[Test]
    public function the_url_requested_is_rebuilt_from_the_checked_parts(): void
    {
        Http::fake(['*' => fn () => Http::response($this->video())]);

        Mediatheque::ingest(Source::url('HTTPS://CDN.Example.com/clips/clip.mp4?token=a%20b#@127.0.0.1/'));
        Mediatheque::ingest(Source::url('https://cdn.example.com'));

        $this->assertSame(['https://cdn.example.com/clips/clip.mp4?token=a%20b', 'https://cdn.example.com/'], Http::recorded()->map(fn (array $pair) => $pair[0]->url())->all());
        $this->assertSame(['cdn.example.com', 'cdn.example.com'], $this->resolver->resolved);
    }

    #[Test]
    public function a_redirect_body_does_not_stay_in_the_downloaded_file(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>';
        Http::fake([
            'https://cdn.example.com/image.svg' => Http::response($this->video(), 302, ['Location' => '/final.svg']),
            'https://cdn.example.com/final.svg' => Http::response($svg),
        ]);

        $media = Mediatheque::ingest(Source::url('https://cdn.example.com/image.svg'));

        $this->assertSame('image', $media->type());
        $original = $media->original();
        $this->assertInstanceOf(File::class, $original);
        $this->assertSame('image/svg+xml', $original->mime());
        $this->assertLessThan(1000, $original->size());
    }

    #[Test]
    public function an_empty_final_response_does_not_keep_the_redirect_body(): void
    {
        Http::fake([
            'https://cdn.example.com/clip.mp4' => Http::response($this->video(), 302, ['Location' => '/empty.mp4']),
            'https://cdn.example.com/empty.mp4' => Http::response(''),
        ]);

        $exception = $this->rejection(Source::url('https://cdn.example.com/clip.mp4'));
        $this->assertNotSame(RejectionReason::ForbiddenUrl, $exception->reason);
        $this->assertSame(0, Media::query()->count());
    }

    #[Test]
    public function http_is_allowed_by_the_config(): void
    {
        config(['mediatheque.ingest.urls.allow_http' => true]);
        Http::fake(['http://cdn.example.com/*' => fn () => Http::response($this->video())]);

        $this->assertSame('video', Mediatheque::ingest(Source::url('http://cdn.example.com/clip.mp4'))->type());

        // Its port is http's, and the guard still applies
        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('http://cdn.example.com:443/clip.mp4'));
        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('http://internal.example.com/clip.mp4'));
    }

    #[Test]
    public function a_list_of_hosts_in_the_config_allows_them_and_their_subdomains(): void
    {
        config(['mediatheque.ingest.urls.hosts' => ['cdn.example.com']]);
        Http::fake(['*' => fn () => Http::response($this->video())]);

        $this->assertSame('video', Mediatheque::ingest(Source::url('https://cdn.example.com/clip.mp4'))->type());
        $this->assertSame('video', Mediatheque::ingest(Source::url('https://files.cdn.example.com/clip.mp4'))->type());
        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://other.example.org/clip.mp4'));
        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://93.184.216.34/clip.mp4'));
        Http::assertSentCount(2);
    }

    #[Test]
    public function a_host_that_only_ends_like_an_allowed_one_is_refused(): void
    {
        $this->resolver->hosts['evilcdn.example.com'] = ['93.184.216.40'];
        Http::fake();

        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://evilcdn.example.com/clip.mp4', hosts: ['cdn.example.com']));
    }

    #[Test]
    public function the_hosts_of_a_call_replace_the_config(): void
    {
        config(['mediatheque.ingest.urls.hosts' => ['cdn.example.com']]);
        Http::fake(['*' => fn () => Http::response($this->video())]);

        $this->assertSame('video', Mediatheque::ingest(Source::url('https://other.example.org/clip.mp4', hosts: ['example.org']))->type());
        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://cdn.example.com/clip.mp4', hosts: ['example.org']));
    }

    #[Test]
    public function an_allowed_host_still_needs_a_public_address(): void
    {
        Http::fake();

        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://internal.example.com/clip.mp4', hosts: ['example.com']));
        Http::assertNothingSent();
    }

    #[Test]
    public function a_host_that_does_not_resolve_is_unreadable(): void
    {
        Http::fake();

        $this->assertRejected(RejectionReason::Unreadable, Source::url('https://missing.example.com/clip.mp4'));
        Http::assertNothingSent();
    }

    #[Test]
    public function it_follows_a_redirect_to_a_public_host(): void
    {
        Http::fake([
            'https://cdn.example.com/clip.mp4' => Http::response('', 302, ['Location' => 'https://files.cdn.example.com/signed/clip.mp4?token=1']),
            'https://files.cdn.example.com/signed/clip.mp4*' => Http::response('', 301, ['Location' => '../final.mp4']),
            'https://files.cdn.example.com/final.mp4' => fn () => Http::response($this->video()),
        ]);

        $media = Mediatheque::ingest(Source::url('https://cdn.example.com/clip.mp4'));

        $this->assertSame('video', $media->type());
        Http::assertSentCount(3);
        $this->assertSame(['cdn.example.com', 'files.cdn.example.com', 'files.cdn.example.com'], $this->resolver->resolved);
    }

    #[Test]
    public function a_redirect_to_a_private_address_is_refused(): void
    {
        Http::fake([
            'https://cdn.example.com/*' => Http::response('', 302, ['Location' => 'https://internal.example.com/secret']),
            'https://internal.example.com/*' => Http::response('secret'),
        ]);

        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://cdn.example.com/clip.mp4'));
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_redirect_to_a_private_ip_or_to_http_is_refused(): void
    {
        Http::fake([
            'https://cdn.example.com/metadata' => Http::response('', 307, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            'https://cdn.example.com/loopback' => Http::response('', 308, ['Location' => 'https://[::1]/admin']),
            'https://cdn.example.com/plain' => Http::response('', 302, ['Location' => 'http://other.example.org/clip.mp4']),
        ]);

        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://cdn.example.com/metadata'));
        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://cdn.example.com/loopback'));
        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://cdn.example.com/plain'));
        Http::assertSentCount(3);
    }

    #[Test]
    public function redirects_stop_at_the_configured_number(): void
    {
        Http::fake([
            'https://cdn.example.com/loop*' => Http::response('', 302, ['Location' => '/loop']),
        ]);

        $exception = $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://cdn.example.com/loop'));
        $this->assertStringContainsString('redirects more than 3 times', $exception->getMessage());
        Http::assertSentCount(4);
    }

    #[Test]
    public function redirects_can_be_turned_off(): void
    {
        config(['mediatheque.ingest.urls.redirects' => 0]);
        Http::fake([
            'https://cdn.example.com/clip.mp4' => Http::response('', 302, ['Location' => 'https://files.cdn.example.com/clip.mp4']),
        ]);

        $this->assertRejected(RejectionReason::ForbiddenUrl, Source::url('https://cdn.example.com/clip.mp4'));
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_file_announced_larger_than_ingest_accepts_is_rejected(): void
    {
        Http::fake(['*' => Http::response('small', 200, ['Content-Length' => (string) (20 * 1024 ** 4)])]);

        $this->assertRejected(RejectionReason::TooLarge, Source::url('https://cdn.example.com/huge.mp4'));
    }

    #[Test]
    public function a_file_larger_than_every_type_accepts_is_rejected(): void
    {
        config([
            'mediatheque.ingest.max_size' => 1000,
            'mediatheque.types' => ['video' => ['mimes' => ['video/*'], 'max_size' => 2000]],
        ]);
        Http::fake(['*' => fn () => Http::response($this->video())]);

        $exception = $this->assertRejected(RejectionReason::TooLarge, Source::url('https://cdn.example.com/clip.mp4'));
        $this->assertStringContainsString('2000 bytes', $exception->getMessage());
    }

    #[Test]
    public function the_type_max_size_applies_once_the_file_is_read(): void
    {
        config(['mediatheque.types.video.max_size' => 1000]);
        Http::fake(['*' => fn () => Http::response($this->video())]);

        $exception = $this->assertRejected(RejectionReason::TooLarge, Source::url('https://cdn.example.com/clip.mp4'));
        $this->assertStringContainsString('a video can\'t be larger than 1000 bytes', $exception->getMessage());
    }

    #[Test]
    public function a_timeout_is_unreadable(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 120001 milliseconds with 0 bytes received'));

        $exception = $this->assertRejected(RejectionReason::Unreadable, Source::url('https://cdn.example.com/slow.mp4'));
        $this->assertStringContainsString('took longer than 120 seconds', $exception->getMessage());
    }

    #[Test]
    public function an_error_status_is_unreadable(): void
    {
        Http::fake(['*' => Http::response('Not found', 404)]);

        $exception = $this->assertRejected(RejectionReason::Unreadable, Source::url('https://cdn.example.com/missing.mp4'));
        $this->assertStringContainsString('404', $exception->getMessage());
    }

    #[Test]
    public function the_content_decides_the_type_not_the_url(): void
    {
        Http::fake(['*' => Http::response('<?php echo "hi";', 200, ['Content-Type' => 'video/mp4'])]);

        $exception = $this->rejection(Source::url('https://cdn.example.com/clip.mp4'));
        $this->assertContains($exception->reason, [RejectionReason::UnknownType, RejectionReason::MimeNotAllowed]);
    }
}
