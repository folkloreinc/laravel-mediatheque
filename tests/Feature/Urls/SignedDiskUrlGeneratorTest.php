<?php

namespace Folklore\Mediatheque\Tests\Feature\Urls;

use Folklore\Mediatheque\Contracts\Models\File;
use Folklore\Mediatheque\Contracts\Models\Media as MediaContract;
use Folklore\Mediatheque\Contracts\UrlGenerator;
use Folklore\Mediatheque\Enums\Visibility;
use Folklore\Mediatheque\Exceptions\InvalidConfig;
use Folklore\Mediatheque\Support\MediathequeConfig;
use Folklore\Mediatheque\Tests\Concerns\CreatesMedia;
use Folklore\Mediatheque\Tests\Contracts\UrlGeneratorContractTests;
use Folklore\Mediatheque\Tests\DatabaseTestCase;
use Folklore\Mediatheque\Tests\Support\FakeUrlSigner;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Date;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

/**
 * Temporary URLs signed by a CDN's own signer (#129, docs/decisions/0007):
 * the disk's public URL, at the CDN, signed by the `UrlSigner` that
 * `urls.signers` sets for the disk.
 */
class SignedDiskUrlGeneratorTest extends DatabaseTestCase
{
    use CreatesMedia;
    use UrlGeneratorContractTests;

    private FakeUrlSigner $signer;

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // A disk behind a CDN, which can't sign URLs itself
        $app['config']->set('filesystems.disks.cdn', [
            'driver' => 'local',
            'root' => sys_get_temp_dir().'/mediatheque-signed-urls',
            'url' => 'https://cdn.example.com/media',
        ]);
        $app['config']->set('filesystems.disks.media', [
            'driver' => 'local',
            'root' => sys_get_temp_dir().'/mediatheque-urls',
            'url' => 'https://origin.example.com/media',
            'serve' => true,
        ]);
        $app['config']->set('mediatheque.urls.temporary_ttl', 900);
        $app['config']->set('mediatheque.urls.signers', ['cdn' => FakeUrlSigner::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->signer = new FakeUrlSigner;
        $this->app?->instance(FakeUrlSigner::class, $this->signer);
    }

    protected function urlGenerator(): UrlGenerator
    {
        return app(UrlGenerator::class);
    }

    protected function storedFile(Visibility $visibility, string $disk = 'cdn'): File
    {
        $media = $this->createMedia(['visibility' => $visibility]);

        return $this->createFile($media, 'original', ['source' => $disk, 'path' => 'video/'.$media->uid.'/original.mp4', 'name' => 'Spring clip.mp4']);
    }

    protected function storedMedia(Visibility $visibility, ?string $name): MediaContract
    {
        $media = $this->createMedia(['visibility' => $visibility, 'name' => $name]);
        $this->createFile($media, 'original', ['source' => 'cdn', 'path' => 'video/'.$media->uid.'/original.mp4', 'name' => 'Spring clip.mp4']);

        return $media;
    }

    protected function downloadedAs(string $url): ?string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $disposition = $query['disposition'] ?? null;
        if (! is_string($disposition)) {
            return null;
        }

        return preg_match("/filename\\*=UTF-8''([^;]+)/", $disposition, $match) === 1 ? rawurldecode($match[1]) : null;
    }

    protected function downloadsFiles(): bool
    {
        return true;
    }

    protected function temporaryTtl(): int
    {
        return 900;
    }

    #[Test]
    public function a_private_file_gets_its_cdn_url_signed_by_the_disk_s_signer(): void
    {
        Date::setTestNow('2026-10-16 12:00:00');
        $file = $this->storedFile(Visibility::Private);

        $url = (string) $file->url();

        $this->assertStringStartsWith('https://cdn.example.com/media/'.$file->path().'?expires='.Date::now()->addSeconds(900)->getTimestamp(), $url);
        $this->assertStringContainsString('&token=', $url);
        $this->assertSame([['url' => 'https://cdn.example.com/media/'.$file->path(), 'expiration' => Date::now()->addSeconds(900)->getTimestamp(), 'contentDisposition' => null]], $this->signer->signed);
    }

    #[Test]
    public function the_signer_gets_the_content_disposition_of_a_download(): void
    {
        $file = $this->storedFile(Visibility::Private);

        $file->temporaryUrl(Date::now()->addMinutes(5), download: 'Été.mp4');

        $this->assertSame('attachment; filename="Ete.mp4"; filename*=UTF-8\'\'%C3%89t%C3%A9.mp4', $this->signer->signed[0]['contentDisposition'] ?? null);
    }

    #[Test]
    public function a_public_file_keeps_its_disk_url(): void
    {
        $file = $this->storedFile(Visibility::Public);

        $this->assertSame('https://cdn.example.com/media/'.$file->path(), $file->url());
        $this->assertSame([], $this->signer->signed);
    }

    #[Test]
    public function a_disk_without_a_signer_signs_its_own_urls(): void
    {
        $file = $this->storedFile(Visibility::Private, 'media');

        $url = (string) $file->url();

        $this->assertStringContainsString('signature=', $url);
        $this->assertStringNotContainsString('cdn.example.com', $url);
        $this->assertSame([], $this->signer->signed);
    }

    #[Test]
    public function a_signer_must_be_a_url_signer(): void
    {
        foreach ([['cdn' => stdClass::class], ['cdn' => 'App\\Missing'], ['cdn' => 12], 'cdn'] as $signers) {
            config(['mediatheque.urls.signers' => $signers]);

            $this->assertThrows(fn () => app(MediathequeConfig::class)->validate(), InvalidConfig::class);
        }
    }
}
