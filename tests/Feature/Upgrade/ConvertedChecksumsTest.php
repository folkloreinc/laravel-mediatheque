<?php

namespace Folklore\Mediatheque\Tests\Feature\Upgrade;

use Folklore\Image\Exceptions\SourceNotFound;
use Folklore\Image\Facades\Image;
use Folklore\Image\ImageServiceProvider;
use Folklore\Mediatheque\Console\InstallCommand;
use Folklore\Mediatheque\Images\MediaResolver;
use Folklore\Mediatheque\Models\Media;
use Folklore\Mediatheque\ServiceProvider;
use Folklore\Mediatheque\Tests\Support\V1Database;
use Folklore\Mediatheque\Tests\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;

/**
 * Files converted from 1.x have no checksum, so their images had no
 * `laravel-image` URL until `--checksums` computes it (#220).
 */
class ConvertedChecksumsTest extends TestCase
{
    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ImageServiceProvider::class,
            ServiceProvider::class,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->startFromAnEmptyDatabase();
        Storage::fake('public');

        Artisan::call('migrate', ['--path' => [self::fixturePath('v1/migrations'), self::applicationMigrations()], '--realpath' => true]);
        DB::table('pages')->insert(['id' => 1, 'title' => 'Page']);
        (new V1Database)->seed();

        foreach (InstallCommand::upgradeMigrations() as $path) {
            $migration = require $path;
            if (! is_object($migration) || ! method_exists($migration, 'up')) {
                $this->fail('The migration has no up().');
            }
            $migration->up();
        }

        $this->assertSame(0, Artisan::call('mediatheque:upgrade', ['--force' => true]), Artisan::output());
    }

    private function checksums(): string
    {
        Artisan::call('mediatheque:upgrade', ['--checksums' => true]);

        return Artisan::output();
    }

    /**
     * Stores the files of the 1.x fixture on their disk.
     */
    private function storeFiles(): void
    {
        foreach (DB::table('mediatheque_files')->pluck('path') as $path) {
            $this->assertIsString($path);
            Storage::disk('public')->put($path, 'content of '.$path);
        }
    }

    #[Test]
    public function a_converted_image_gets_a_resized_url_once_its_checksum_is_computed(): void
    {
        $this->storeFiles();
        $image = Media::query()->findOrFail(1);
        $this->assertNull($image->original()?->checksum(), '1.x stored no checksum.');

        try {
            app(MediaResolver::class)->resolve($image);
            $this->fail('A file without a checksum doesn\'t resolve.');
        } catch (SourceNotFound) {
        }

        $output = $this->checksums();

        $this->assertMatchesRegularExpression('/Files without a checksum \.+ \d+ computed/', $output);
        $checksum = hash('sha256', 'content of media/image/1-original.jpg');
        $image = Media::query()->findOrFail(1);
        $this->assertSame($checksum, $image->original()?->checksum());
        $this->assertSame(0, DB::table('mediatheque_files')->whereNull('checksum')->count(), 'Every stored file has one.');

        $source = app(MediaResolver::class)->resolve($image);
        $this->assertSame(substr($checksum, 0, 8), $source->version);
        $url = Image::for($image)->width(200)->signed(false)->url();
        $this->assertStringContainsString($image->uid(), $url);
        $this->assertNotSame($image->original()->url(), $url, 'The thumbnail is a resized image, not the original.');
    }

    #[Test]
    public function it_only_writes_the_checksum_and_reads_only_the_files_that_have_none_when_run_again(): void
    {
        $this->storeFiles();
        $before = DB::table('mediatheque_files')->orderBy('id')->get(['id', 'source', 'path', 'name', 'mime', 'size'])->all();
        $stored = Storage::disk('public')->allFiles();

        $this->checksums();

        $this->assertEquals($before, DB::table('mediatheque_files')->orderBy('id')->get(['id', 'source', 'path', 'name', 'mime', 'size'])->all());
        $this->assertSame($stored, Storage::disk('public')->allFiles(), 'No file is moved or deleted.');

        // A checksum already there is never read again
        DB::table('mediatheque_files')->where('id', 1)->update(['checksum' => str_repeat('a', 64)]);
        $this->assertMatchesRegularExpression('/Files without a checksum \.+ 0 computed/', $this->checksums());
        $this->assertSame(str_repeat('a', 64), DB::table('mediatheque_files')->where('id', 1)->value('checksum'));
    }

    #[Test]
    public function a_missing_file_is_reported_and_keeps_no_checksum(): void
    {
        $this->storeFiles();
        Storage::disk('public')->delete('media/image/1-original.jpg');

        $this->assertSame(1, Artisan::call('mediatheque:upgrade', ['--checksums' => true]));
        $output = Artisan::output();

        $this->assertStringContainsString('1 files can\'t be read', $output);
        $this->assertStringContainsString('public:media/image/1-original.jpg', $output);
        $this->assertNull(Media::query()->findOrFail(1)->original()?->checksum());

        // Once restored, a new run computes it
        Storage::disk('public')->put('media/image/1-original.jpg', 'restored');
        $this->assertMatchesRegularExpression('/Files without a checksum \.+ 1 computed/', $this->checksums());
        $this->assertSame(hash('sha256', 'restored'), Media::query()->findOrFail(1)->original()?->checksum());
    }
}
