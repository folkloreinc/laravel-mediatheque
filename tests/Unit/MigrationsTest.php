<?php

namespace Folklore\Mediatheque\Tests\Unit;

use Folklore\Mediatheque\Console\InstallCommand;
use Folklore\Mediatheque\Support\Migrations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The paths of the package's migrations, for the test cases of the
 * packages and applications built on it (#181).
 */
class MigrationsTest extends TestCase
{
    #[Test]
    public function the_paths_are_the_package_s_migrations_in_the_order_they_run(): void
    {
        $paths = Migrations::paths();

        $this->assertNotSame([], $paths);
        $this->assertSame(InstallCommand::migrations(), $paths);
        foreach ($paths as $path) {
            $this->assertFileExists($path);
            $this->assertStringStartsWith(dirname(__DIR__, 2).'/database/migrations/', $path);
        }
        $names = array_map(basename(...), $paths);
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names, 'Their timestamps keep them in order when a migrator loads them.');
        $this->assertStringContainsString('create_mediatheque_tables', $names[0]);
    }

    #[Test]
    public function every_migration_of_a_new_install_is_listed(): void
    {
        $files = glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [];
        $upgrade = array_filter($files, fn (string $file) => str_contains(basename($file), 'from_1x'));

        $this->assertEqualsCanonicalizing(array_values(array_diff($files, $upgrade)), Migrations::paths());
    }
}
