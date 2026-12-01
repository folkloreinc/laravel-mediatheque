<?php

namespace Folklore\Mediatheque\Tests\Feature\Ingest;

use Folklore\Mediatheque\Enums\RejectionReason;
use Folklore\Mediatheque\Exceptions\FileRejected;
use Folklore\Mediatheque\Ingest\Url\Target;
use Folklore\Mediatheque\Ingest\Url\UrlDownloader;
use Folklore\Mediatheque\Ingest\Url\UrlPolicy;
use Folklore\Mediatheque\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;

/**
 * The transfer of a checked URL, with curl, from a local HTTP server
 * (`php -S`). The host `files.invalid` never resolves: a request reaches
 * the server only through the address the target pins.
 *
 * The guard refuses loopback, so these tests start from a target, as the
 * guard returns it, rather than from a URL.
 */
#[RequiresPhpExtension('curl')]
class UrlTransferTest extends TestCase
{
    private const string HOST = 'files.invalid';

    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    private string $path;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $socket = @stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            return;
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/../../Support/url-server.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (! is_resource($process)) {
            return;
        }

        for ($attempt = 0; $attempt < 50; $attempt++) {
            $connection = @fsockopen('127.0.0.1', $port, $code, $message, 0.1);
            if ($connection !== false) {
                fclose($connection);
                self::$server = $process;
                self::$port = $port;

                return;
            }
            usleep(100000);
        }

        proc_terminate($process, 9);
        proc_close($process);
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server, 9);
            proc_close(self::$server);
        }
        self::$server = null;

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$server === null) {
            $this->markTestSkipped('The local HTTP server could not be started.');
        }

        $this->path = (string) tempnam(sys_get_temp_dir(), 'mediatheque-transfer-');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    private function target(string $path): Target
    {
        return new Target('http://'.self::HOST.':'.self::$port.$path, self::HOST, self::$port, '127.0.0.1');
    }

    private function transfer(string $path, ?int $maxSize = 1024 * 1024, int $timeout = 10): string
    {
        $response = app(UrlDownloader::class)->transfer($this->target($path), new UrlPolicy(allowHttp: true, timeout: $timeout, connectTimeout: 2), $maxSize, $this->path, $timeout);
        $this->assertSame(200, $response->status());

        return (string) file_get_contents($this->path);
    }

    private function rejection(string $path, ?int $maxSize = 1024 * 1024, int $timeout = 10): FileRejected
    {
        try {
            $this->transfer($path, $maxSize, $timeout);
        } catch (FileRejected $exception) {
            return $exception;
        }

        $this->fail('The transfer was not stopped.');
    }

    #[Test]
    public function curl_connects_to_the_pinned_address_and_keeps_the_host(): void
    {
        $this->assertSame(self::HOST.':'.self::$port, $this->transfer('/host'));
    }

    #[Test]
    public function the_application_s_client_options_do_not_change_the_handler_or_the_address(): void
    {
        // `stream` would choose Guzzle's stream handler, which resolves the
        // host itself; a proxy would connect elsewhere
        Http::globalOptions(['stream' => true, 'proxy' => 'http://127.0.0.1:1', 'curl' => [CURLOPT_CONNECT_TO => ['::192.0.2.1:']]]);

        $this->assertSame(self::HOST.':'.self::$port, $this->transfer('/host'));
    }

    #[Test]
    public function a_redirect_is_returned_rather_than_followed(): void
    {
        $response = app(UrlDownloader::class)->transfer($this->target('/redirect'), new UrlPolicy(allowHttp: true), null, $this->path, 10);

        $this->assertSame(302, $response->status());
        $this->assertSame('/host', $response->header('Location'));
    }

    #[Test]
    public function an_announced_size_over_the_limit_stops_the_transfer_at_the_headers(): void
    {
        $this->assertSame(RejectionReason::TooLarge, $this->rejection('/announced')->reason);
        clearstatcache(true, $this->path);
        $this->assertSame(0, (int) filesize($this->path), 'No byte of the body was written.');
    }

    #[Test]
    public function an_endless_body_stops_at_the_limit(): void
    {
        $started = microtime(true);

        $exception = $this->rejection('/endless', 1024 * 1024);

        $this->assertSame(RejectionReason::TooLarge, $exception->reason);
        $this->assertLessThan(5, microtime(true) - $started);
        clearstatcache(true, $this->path);
        $this->assertLessThan(2 * 1024 * 1024, (int) filesize($this->path), 'Much more than the limit was written.');
    }

    #[Test]
    public function the_timeout_stops_a_slow_transfer(): void
    {
        $started = microtime(true);

        $exception = $this->rejection('/slow', timeout: 1);

        $this->assertSame(RejectionReason::Unreadable, $exception->reason);
        $this->assertStringContainsString('took longer than', $exception->getMessage());
        $this->assertLessThan(4, microtime(true) - $started);
    }
}
