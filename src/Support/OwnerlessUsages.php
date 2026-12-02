<?php

namespace Folklore\Mediatheque\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * The usages (rows of `medias_pivot`) whose owner no longer exists (#149).
 *
 * 1.x `HasMedias` didn't detach a deleted model's media, and imports or raw
 * deletes can leave such rows too. They keep their media in use, and
 * protected from deletion, for ever: `HasMedias` only detaches on the
 * `deleted` event of a model that exists.
 *
 * A morph type resolves to a model through the morph map, or as a class
 * name. Its owners are read without global scopes, so a soft-deleted owner
 * keeps its usages, and an owner is missing only when the database finds
 * none for the row's id. A type that resolves to no model, or whose table
 * is missing, or whose key can't hold the rows' ids, is reported and its
 * rows are left; so is a type none of whose owners exists, unless the
 * caller accepts it.
 *
 * @internal
 */
final readonly class OwnerlessUsages
{
    /**
     * @param  string  $table  The `medias_pivot` table, with its prefix
     * @param  int<1, max>  $batch
     */
    public function __construct(
        private Connection $db,
        private string $table,
        private int $batch = 500,
    ) {}

    public static function make(int $batch = 500): self
    {
        $media = Models::media();

        return new self((new $media)->getConnection(), Models::table('medias_pivot'), max(1, $batch));
    }

    /**
     * What `inspect()` and `remove()` find, by morph type:
     *
     * - `missing`: the rows whose owner no longer exists (deleted, for
     *   `remove()`), and `rows`: all the rows of those types;
     * - `refused`: the types none of whose owners exists, left unless
     *   accepted: the type may no longer name the models that wrote the rows
     *   (a morph alias given to another model, a key that changed);
     * - `unverifiable`: the rows of the types whose key can't hold the rows'
     *   ids (integer keys and ids that are not, or ids the database can't
     *   cast to the key's type): left;
     * - `unresolved`: the rows of the types that resolve to no model: left.
     */
    private const array NOTHING = ['missing' => [], 'rows' => [], 'refused' => [], 'unverifiable' => [], 'unresolved' => []];

    /**
     * The rows whose owner no longer exists, and the types it leaves.
     * Changes nothing.
     *
     * @return array{missing: array<string, int>, rows: array<string, int>, refused: list<string>, unverifiable: array<string, int>, unresolved: array<string, int>}
     */
    public function inspect(): array
    {
        return $this->walk(false, []);
    }

    /**
     * Delete the rows whose owner no longer exists, except those of a type
     * none of whose owners exists, unless the type is accepted. Returns what
     * it deleted, as `inspect()` counts it. Running it again deletes nothing
     * more.
     *
     * @param  list<string>  $acceptedTypes  The morph types whose rows are deleted even when none of their owners exists
     * @return array{missing: array<string, int>, rows: array<string, int>, refused: list<string>, unverifiable: array<string, int>, unresolved: array<string, int>}
     */
    public function remove(array $acceptedTypes = []): array
    {
        return $this->walk(true, $acceptedTypes);
    }

    /**
     * @param  list<string>  $acceptedTypes
     * @return array{missing: array<string, int>, rows: array<string, int>, refused: list<string>, unverifiable: array<string, int>, unresolved: array<string, int>}
     */
    private function walk(bool $delete, array $acceptedTypes): array
    {
        $found = self::NOTHING;

        foreach ($this->types() as $type) {
            $total = $this->query()->where('morphable_type', $type)->whereNotNull('morphable_id')->count();
            $owner = self::owner($type);
            if ($owner === null) {
                $found['unresolved'][$type] = $total;

                continue;
            }

            $gone = $this->goneIds($type, $owner);
            if ($gone === null) {
                $found['unverifiable'][$type] = $total;

                continue;
            }

            $count = $this->rowsOf($type, $gone, false);
            if ($count === 0) {
                continue;
            }

            $found['rows'][$type] = $total;
            if ($count === $total && ! in_array($type, $acceptedTypes, true)) {
                $found['refused'][] = $type;
                $found['missing'][$type] = $delete ? 0 : $count;

                continue;
            }

            $found['missing'][$type] = $delete ? $this->rowsOf($type, $gone, true) : $count;
        }

        return $found;
    }

    /**
     * The ids of this type's rows that no owner has, read in batches from
     * the owner's own connection, or null when the owner's key can't hold
     * them. Integer keys are compared as integers. Other keys are compared
     * by the database: an id that differs as a string from every key found
     * is confirmed with a query of its own, since a collation or a column
     * type may match it (a ULID in another case, a uuid column).
     *
     * @return list<int|string>|null
     */
    private function goneIds(string $type, Model $owner): ?array
    {
        $key = $owner->getKeyName();
        $integers = in_array($owner->getKeyType(), ['int', 'integer'], true);

        try {
            // A savepoint inside a transaction: on PostgreSQL, a failed query
            // aborts the transaction it runs in
            return $owner->getConnection()->transaction(function () use ($type, $owner, $key, $integers): ?array {
                $gone = [];
                $last = null;

                do {
                    $query = $this->query()->where('morphable_type', $type);
                    if ($last !== null) {
                        $query->where('morphable_id', '>', $last);
                    }
                    $ids = array_values(array_filter(
                        $query->distinct()->orderBy('morphable_id')->limit($this->batch)->pluck('morphable_id')->all(),
                        fn (mixed $id) => is_int($id) || is_string($id),
                    ));

                    if ($ids === []) {
                        break;
                    }

                    if ($integers) {
                        if (array_filter($ids, fn (int|string $id) => ! is_int($id) && preg_match('/^-?\d+$/', $id) !== 1) !== []) {
                            return null;
                        }
                        $found = array_map(intval(...), array_filter($owner->newQueryWithoutScopes()->whereIn($key, $ids)->pluck($key)->all(), is_numeric(...)));
                        $gone = [...$gone, ...array_filter($ids, fn (int|string $id) => ! in_array((int) $id, $found, true))];
                    } else {
                        $found = array_map(fn (mixed $value) => is_scalar($value) ? (string) $value : '', $owner->newQueryWithoutScopes()->whereIn($key, $ids)->pluck($key)->all());
                        $gone = [...$gone, ...array_filter(
                            $ids,
                            fn (int|string $id) => ! in_array((string) $id, $found, true)
                                && ! $owner->newQueryWithoutScopes()->where($key, $id)->exists(),
                        )];
                    }

                    $last = end($ids);
                } while (count($ids) === $this->batch);

                return $gone;
            });
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * Count, or delete, this type's rows with these ids.
     *
     * @param  list<int|string>  $ids
     */
    private function rowsOf(string $type, array $ids, bool $delete): int
    {
        $count = 0;
        foreach (array_chunk($ids, $this->batch) as $chunk) {
            $rows = $this->query()->where('morphable_type', $type)->whereIn('morphable_id', $chunk);
            $count += $delete ? $rows->delete() : $rows->count();
        }

        return $count;
    }

    /**
     * @return list<string>
     */
    private function types(): array
    {
        return array_values(array_filter(
            $this->query()->distinct()->orderBy('morphable_type')->pluck('morphable_type')->all(),
            fn (mixed $type) => is_string($type) && $type !== '',
        ));
    }

    /**
     * The model of a morph type, when it resolves to one whose table exists.
     */
    private static function owner(string $type): ?Model
    {
        $class = Relation::getMorphedModel($type) ?? $type;
        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        try {
            $model = new $class;

            return $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable()) ? $model : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function query(): Builder
    {
        return $this->db->table($this->table);
    }
}
