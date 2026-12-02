<?php

namespace Folklore\Mediatheque\Tests\Feature\Support;

use Folklore\Mediatheque\Console\InstallCommand;
use Folklore\Mediatheque\Support\OwnerlessUsages;
use Folklore\Mediatheque\Tests\Concerns\CreatesMedia;
use Folklore\Mediatheque\Tests\Support\Document;
use Folklore\Mediatheque\Tests\Support\Page;
use Folklore\Mediatheque\Tests\TestCase;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * Owners keyed by strings (`morphUsingUuids()`), whose ids the database may
 * match although they differ as strings: a case-insensitive collation
 * (MySQL), a `uuid` column read back in lowercase (PostgreSQL). A usage is
 * removed only when the database finds no owner for it, and a type whose
 * key can't hold the rows' ids is left (#149).
 */
class OwnerlessUsagesStringKeysTest extends TestCase
{
    use CreatesMedia;

    private const string OWNER = '0190a6f2-7c3e-7b41-9a2d-4e5f6a7b8c9d';

    private const string GONE = '0190a6f2-0000-7000-8000-000000000000';

    private const string PIVOT = 'mediatheque_medias_pivot';

    private int $media;

    protected function setUp(): void
    {
        parent::setUp();

        $this->startFromAnEmptyDatabase();
        Builder::defaultMorphKeyType('uuid');
        Artisan::call('migrate', ['--path' => [...InstallCommand::migrations(), self::applicationMigrations()], '--realpath' => true]);
        if (DB::getDriverName() === 'pgsql') {
            // As a string column keeps them: a uuid column would lowercase
            // the ids it stores
            DB::statement('alter table '.self::PIVOT.' alter column morphable_id type varchar(36)');
        }

        $this->media = $this->createMedia()->id;
    }

    protected function tearDown(): void
    {
        Builder::defaultMorphKeyType('int');
        $this->startFromAnEmptyDatabase();

        parent::tearDown();
    }

    private function usage(string $type, string $id, string $handle): void
    {
        DB::table(self::PIVOT)->insert(['media_id' => $this->media, 'morphable_type' => $type, 'morphable_id' => $id, 'handle' => $handle, 'order' => 0]);
    }

    /**
     * @return list<string>
     */
    private function handles(): array
    {
        return array_values(array_filter(DB::table(self::PIVOT)->orderBy('handle')->pluck('handle')->all(), 'is_string'));
    }

    #[Test]
    public function a_usage_is_removed_only_when_the_database_finds_no_owner(): void
    {
        Document::query()->create(['id' => self::OWNER]);
        // The owner, by an id in another case, and one that is gone
        $this->usage(Document::class, strtoupper(self::OWNER), 'existing');
        $this->usage(Document::class, self::GONE, 'gone');
        $found = Document::query()->whereKey(strtoupper(self::OWNER))->exists();

        // Accepted: where the database finds neither, no owner of the type exists
        $usages = OwnerlessUsages::make()->remove([Document::class]);

        $this->assertSame($found ? ['existing'] : [], $this->handles());
        $this->assertSame([Document::class => $found ? 1 : 2], $usages['missing']);
    }

    #[Test]
    public function a_type_whose_key_cannot_hold_the_ids_is_left_and_reported(): void
    {
        Document::query()->create(['id' => self::OWNER]);
        $this->usage(Document::class, self::OWNER, 'a-document');
        // A morph type given to a model keyed by integers
        $this->usage(Page::class, self::GONE, 'b-page');
        // An id a uuid column can't hold
        $this->usage(Document::class, 'not-a-uuid', 'c-not-a-uuid');
        $castsIds = DB::getDriverName() === 'pgsql';

        $inspected = OwnerlessUsages::make()->inspect();
        $removed = OwnerlessUsages::make()->remove([Page::class, Document::class]);

        foreach ([$inspected, $removed] as $usages) {
            $this->assertArrayNotHasKey(Page::class, $usages['missing']);
            $this->assertSame(1, $usages['unverifiable'][Page::class] ?? null);
            $this->assertSame($castsIds ? 2 : null, $usages['unverifiable'][Document::class] ?? null);
            $this->assertSame($castsIds ? [] : [Document::class => 1], $usages['missing']);
        }
        $this->assertSame($castsIds ? ['a-document', 'b-page', 'c-not-a-uuid'] : ['a-document', 'b-page'], $this->handles());
    }
}
