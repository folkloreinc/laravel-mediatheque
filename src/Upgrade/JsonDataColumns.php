<?php

namespace Folklore\Mediatheque\Upgrade;

use Illuminate\Database\Eloquent\Model;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Throwable;

/**
 * The JSON columns that `laravel-json-data` manages: those an application's
 * model casts with its `JsonDataCast` (#189).
 *
 * Their references follow the models' declarations and the key the front
 * ends read, through `json-data:rewrite-references` (and `folklore:upgrade`
 * on `laravel-folklore`), so `mediatheque:upgrade --references` leaves them
 * alone. The package doesn't depend on `laravel-json-data`: the cast is
 * compared by name.
 *
 * @internal
 */
final class JsonDataColumns
{
    public const string CAST = 'Folklore\JsonData\JsonDataCast';

    public static function installed(): bool
    {
        return class_exists(self::CAST);
    }

    /**
     * The model of each `table.column` that a model casts with `JsonDataCast`,
     * among the application's models of a directory.
     *
     * @return array<string, class-string<Model>>
     */
    public static function in(string $directory, string $namespace = 'App\\Models\\'): array
    {
        return self::installed() ? self::of(self::discover($directory, $namespace)) : [];
    }

    /**
     * A model that can't be built without arguments, or whose constructor
     * throws, is left out: its casts can't be read.
     *
     * @param  iterable<string>  $classes
     * @return array<string, class-string<Model>>
     */
    public static function of(iterable $classes): array
    {
        $columns = [];

        foreach ($classes as $class) {
            if (! is_subclass_of($class, Model::class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
                continue;
            }

            try {
                $model = new $class;
            } catch (Throwable) {
                continue;
            }

            foreach ($model->getCasts() as $attribute => $cast) {
                if (is_a(explode(':', $cast, 2)[0], self::CAST, true)) {
                    $columns[$model->getTable().'.'.$attribute] ??= $class;
                }
            }
        }

        return $columns;
    }

    /**
     * The classes of a directory's PHP files, by their path under the
     * namespace, that exist.
     *
     * @return list<string>
     */
    public static function discover(string $directory, string $namespace = 'App\\Models\\'): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $classes = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $relative = substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1, -4);
                $class = $namespace.str_replace('/', '\\', $relative);
                if (class_exists($class)) {
                    $classes[] = $class;
                }
            }
        }
        sort($classes);

        return $classes;
    }
}
