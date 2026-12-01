<?php

namespace Folklore\Mediatheque\Tests\Feature\Urls;

use DateTimeImmutable;
use DateTimeInterface;
use Folklore\Mediatheque\Contracts\Models\File;
use Folklore\Mediatheque\Contracts\UrlGenerator;
use Folklore\Mediatheque\Facades\Mediatheque;
use Folklore\Mediatheque\Jobs\ProbeMedia;
use Folklore\Mediatheque\Tests\DatabaseTestCase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;

/**
 * An application serves files through its own URLs by binding the
 * UrlGenerator contract in its service provider (docs/architecture.md,
 * Extension).
 */
class CustomUrlGeneratorTest extends DatabaseTestCase
{
    #[Test]
    public function files_get_their_urls_from_the_application_s_generator(): void
    {
        Storage::fake('public');
        Bus::fake([ProbeMedia::class]);
        app()->singleton(UrlGenerator::class, fn () => new class implements UrlGenerator
        {
            public function url(File $file): string
            {
                return 'https://cdn.example.com/'.$file->path();
            }

            public function temporaryUrl(File $file, DateTimeInterface $expiration, bool|string $download = false): string
            {
                return 'https://cdn.example.com/'.$file->path().'?expires='.$expiration->getTimestamp();
            }
        });

        $original = Mediatheque::ingest(self::fixturePath('media/image.jpg'))->original();

        $this->assertNotNull($original);
        $this->assertSame('https://cdn.example.com/'.$original->path(), $original->url());
        $this->assertSame('https://cdn.example.com/'.$original->path().'?expires=0', $original->temporaryUrl(new DateTimeImmutable('@0')));
    }
}
