<?php

namespace Folklore\Mediatheque\Support;

/**
 * The paths of the package's migrations, in the order they run, for the
 * test cases of the packages and applications built on it:
 *
 * ```php
 * $this->loadMigrationsFrom(Migrations::paths());
 * ```
 *
 * An application installs them with `php artisan mediatheque:install`,
 * which publishes them. A later release adds its own at the end.
 */
final class Migrations
{
    private const array FILES = [
        '2026_10_16_000000_create_mediatheque_tables.php',
        '2026_10_21_000000_update_mediatheque_tables_for_monitoring.php',
        '2026_10_21_000001_drop_mediatheque_uploads_table.php',
        '2026_10_22_000000_create_mediatheque_medias_pivot_table.php',
        '2026_10_25_000000_add_transform_to_mediatheque_medias_table.php',
        '2026_10_26_000000_use_jsonb_in_mediatheque_tables_on_postgresql.php',
        '2026_10_28_000000_make_mediatheque_progress_nullable.php',
    ];

    /**
     * The migrations of a new install. Their file names start with a
     * timestamp, so a migrator that loads them from the package runs them
     * in this order.
     *
     * @return list<string>
     */
    public static function paths(): array
    {
        return array_map(fn (string $file) => dirname(__DIR__, 2).'/database/migrations/'.$file, self::FILES);
    }
}
