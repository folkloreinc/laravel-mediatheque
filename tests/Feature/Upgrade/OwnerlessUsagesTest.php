<?php

namespace Folklore\Mediatheque\Tests\Feature\Upgrade;

use Folklore\Mediatheque\Console\InstallCommand;
use Folklore\Mediatheque\Tests\Support\Page;
use Folklore\Mediatheque\Tests\Support\Post;
use Folklore\Mediatheque\Tests\Support\V1Database;
use Folklore\Mediatheque\Tests\TestCase;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * The usages that 1.x kept for models it deleted (#149): 1.x `HasMedias`
 * didn't detach a deleted model's media, so their rows in `medias_pivot`
 * would keep the media in use for ever.
 */
class OwnerlessUsagesTest extends TestCase
{
    private const string PIVOT = 'mediatheque_medias_pivot';

    protected function setUp(): void
    {
        parent::setUp();

        $this->startFromAnEmptyDatabase();

        config(['mediatheque.table_prefix' => 'mediatheque_']);
        Artisan::call('migrate', ['--path' => [self::fixturePath('v1/migrations'), self::applicationMigrations()], '--realpath' => true]);
        DB::table('pages')->insert(['id' => 1, 'title' => 'Page']);
        (new V1Database('mediatheque_'))->seed();

        // Page 1 exists (V1Database attaches media 1 to it); pages 7 and 8
        // were deleted, one of them is written with its morph map alias
        Relation::morphMap(['page' => Page::class]);
        $this->usage(Page::class, 7, 'cover');
        $this->usage(Page::class, 7, 'gallery');
        $this->usage('page', 8, 'cover');
        // A soft-deleted post still exists, and keeps its usage
        DB::table('posts')->insert(['id' => 3, 'title' => 'Post', 'deleted_at' => '2020-01-01 00:00:00']);
        $this->usage(Post::class, 3, 'cover');
        // A type that is no model of the application any more
        $this->usage('App\\Models\\Gone', 4, 'cover');
    }

    protected function tearDown(): void
    {
        Relation::morphMap([], false);
        Relation::$morphMap = [];

        parent::tearDown();
    }

    private function usage(string $type, int $id, string $handle): void
    {
        DB::table(self::PIVOT)->insert(['media_id' => 1, 'morphable_type' => $type, 'morphable_id' => $id, 'handle' => $handle, 'order' => 0]);
    }

    private function migrate(): void
    {
        foreach (InstallCommand::upgradeMigrations() as $path) {
            $migration = require $path;
            if (! is_object($migration) || ! method_exists($migration, 'up')) {
                $this->fail('The migration has no up().');
            }
            $migration->up();
        }
    }

    /**
     * @return list<string>
     */
    private function owners(): array
    {
        return array_values(DB::table(self::PIVOT)->where('media_id', 1)->orderBy('id')->get()
            ->map(fn (object $row) => implode('#', array_map(fn (mixed $value) => is_scalar($value) ? (string) $value : '', [$row->morphable_type ?? null, $row->morphable_id ?? null, $row->handle ?? null])))
            ->all());
    }

    #[Test]
    public function the_check_lists_the_usages_of_models_that_no_longer_exist_by_morph_type(): void
    {
        $before = $this->owners();

        $this->assertSame(0, Artisan::call('mediatheque:upgrade', ['--check' => true]));
        $output = Artisan::output();

        $this->assertStringContainsString('Usages of models that no longer exist: they keep their media in use, and the upgrade removes them', $output);
        // Out of the type's rows: page 1, which exists, has two
        $this->assertMatchesRegularExpression('/Folklore\\\\Mediatheque\\\\Tests\\\\Support\\\\Page[ .]+2 of 4 rows/', $output);
        $this->assertMatchesRegularExpression('/page \.+ 1 of 1 rows/', $output);
        $this->assertMatchesRegularExpression('/page \.+ 1 of 1 rows, left: --accept-missing-owner-type=page/', $output);
        $this->assertDoesNotMatchRegularExpression('/Support\\\\Post \.+/', $output);
        $this->assertStringContainsString('Usages of morph types that are no model, left as they are', $output);
        $this->assertMatchesRegularExpression('/App\\\\Models\\\\Gone \.+ 1 rows/', $output);
        $this->assertSame($before, $this->owners(), '--check changes nothing.');
    }

    #[Test]
    public function the_upgrade_removes_the_usages_of_models_that_no_longer_exist(): void
    {
        $this->migrate();

        $this->assertSame(0, Artisan::call('mediatheque:upgrade', ['--force' => true]));
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/Usages of Folklore\\\\Mediatheque\\\\Tests\\\\Support\\\\Page whose model no longer exists[ .]+2 of 3 rows removed/', $output);
        // None of the alias's owners exists: left until accepted
        $this->assertMatchesRegularExpression('/Usages of page whose model no longer exists[ .]+left/', $output);
        $this->assertStringContainsString('No model exists for any usage of page:', $output);
        $this->assertStringContainsString('App\\Models\\Gone', $output);
        $this->assertSame([
            Page::class.'#1#cover',
            'page#8#cover',
            Post::class.'#3#cover',
            'App\\Models\\Gone#4#cover',
        ], $this->owners());

        // Nothing more the second time, until the whole type is accepted
        $this->assertSame(0, Artisan::call('mediatheque:upgrade', ['--force' => true]));
        $this->assertMatchesRegularExpression('/Usages of page whose model no longer exists[ .]+left/', Artisan::output());
        $this->assertCount(4, $this->owners());

        $this->assertSame(0, Artisan::call('mediatheque:upgrade', ['--force' => true, '--accept-missing-owner-type' => ['page']]));
        $this->assertMatchesRegularExpression('/Usages of page whose model no longer exists[ .]+1 of 1 rows removed/', Artisan::output());
        $this->assertSame([
            Page::class.'#1#cover',
            Post::class.'#3#cover',
            'App\\Models\\Gone#4#cover',
        ], $this->owners());
    }
}
