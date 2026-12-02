<?php

namespace Folklore\Mediatheque\Tests\Feature\Support;

use Folklore\Mediatheque\Console\InstallCommand;
use Folklore\Mediatheque\Support\OwnerlessUsages;
use Folklore\Mediatheque\Tests\Concerns\CreatesMedia;
use Folklore\Mediatheque\Tests\Support\Document;
use Folklore\Mediatheque\Tests\TestCase;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * Owners keyed by strings (`morphUsingUuids()`), whose ids the database may
 * match although they differ as strings: a case-insensitive collation
 * (MySQL), a `uuid` column read back in lowercase (PostgreSQL). A usage is
 * removed only when the database finds no owner for it (#149).
 */
class OwnerlessUsagesStringKeysTest extends TestCase
{
    use CreatesMedia;

    private const string OWNER = '0190a6f2-7c3e-7b41-9a2d-4e5f6a7b8c9d';

    protected function setUp(): void
    {
        parent::setUp();

        $this->startFromAnEmptyDatabase();
        Builder::defaultMorphKeyType('uuid');
        Artisan::call('migrate', ['--path' => [...InstallCommand::migrations(), self::applicationMigrations()], '--realpath' => true]);
    }

    protected function tearDown(): void
    {
        Builder::defaultMorphKeyType('int');
        $this->startFromAnEmptyDatabase();

        parent::tearDown();
    }

    #[Test]
    public function a_usage_is_removed_only_when_the_database_finds_no_owner(): void
    {
        Document::query()->create(['id' => self::OWNER]);
        $media = $this->createMedia()->id;
        $upper = strtoupper(self::OWNER);
        $gone = '0190a6f2-0000-7000-8000-000000000000';
        foreach ([self::OWNER, $upper, $gone] as $index => $id) {
            DB::table('mediatheque_medias_pivot')->insert(['media_id' => $media, 'morphable_type' => Document::class, 'morphable_id' => $id, 'handle' => 'h'.$index, 'order' => 0]);
        }
        // What the database says of the id in another case
        $upperExists = Document::query()->whereKey($upper)->exists();

        $usages = OwnerlessUsages::make()->remove();

        // By handle: a uuid column reads the id back in lowercase
        $left = DB::table('mediatheque_medias_pivot')->orderBy('handle')->pluck('handle')->all();
        $this->assertSame($upperExists ? ['h0', 'h1'] : ['h0'], $left);
        $this->assertSame([Document::class => $upperExists ? 1 : 2], $usages['missing']);
        $this->assertSame([Document::class => 3], $usages['rows']);
    }
}
