<?php

namespace Folklore\Mediatheque\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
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
 * is missing, is reported and its rows are left; so is a type none of whose
 * owners exists, unless the caller accepts it.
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
     * The rows whose owner no longer exists, by morph type, with the rows of
     * each such type, and the rows of the types that resolve to no model.
     * Changes nothing.
     *
     * @return array{missing: array<string, int>, rows: array<string, int>, unresolved: array<string, int>, refused: list<string>}
     */
    public function inspect(): array
    {
        return $this->walk(false, false);
    }

    /**
     * Delete the rows whose owner no longer exists, and return the deleted
     * rows by morph type, as `inspect()` counts them. A type none of whose
     * owners exists is left, and listed in `refused`, unless `$wholeTypes`:
     * its class may no longer be the model that wrote the rows (a morph
     * alias given to another model, a key that changed). Running it again
     * deletes nothing more.
     *
     * @return array{missing: array<string, int>, rows: array<string, int>, unresolved: array<string, int>, refused: list<string>}
     */
    public function remove(bool $wholeTypes = false): array
    {
        return $this->walk(true, $wholeTypes);
    }

    /**
     * @return array{missing: array<string, int>, rows: array<string, int>, unresolved: array<string, int>, refused: list<string>}
     */
    private function walk(bool $delete, bool $wholeTypes): array
    {
        $missing = [];
        $rows = [];
        $unresolved = [];
        $refused = [];

        foreach ($this->types() as $type) {
            $total = $this->query()->where('morphable_type', $type)->count();
            $owner = self::owner($type);
            if ($owner === null) {
                $unresolved[$type] = $total;

                continue;
            }

            $count = $this->missingOwners($type, $owner, false);
            if ($count === 0) {
                continue;
            }

            $rows[$type] = $total;
            if ($count === $total && ! $wholeTypes) {
                $refused[] = $type;
                $missing[$type] = $delete ? 0 : $count;

                continue;
            }

            $missing[$type] = $delete ? $this->missingOwners($type, $owner, true) : $count;
        }

        return ['missing' => $missing, 'rows' => $rows, 'unresolved' => $unresolved, 'refused' => $refused];
    }

    /**
     * The rows of this type whose owner is missing, deleted when asked. The
     * owners' keys are read in batches, from the owner's own connection, and
     * an owner is missing only when the database finds none for the row's
     * id: its collation or column type may match ids that differ as strings
     * (a ULID in another case, a uuid column).
     */
    private function missingOwners(string $type, Model $owner, bool $delete): int
    {
        $count = 0;
        $last = null;
        $key = $owner->getKeyName();

        do {
            $query = $this->query()->where('morphable_type', $type);
            if ($last !== null) {
                $query->where('morphable_id', '>', $last);
            }
            $ids = $query->distinct()->orderBy('morphable_id')->limit($this->batch)->pluck('morphable_id')
                ->filter(fn (mixed $id) => is_int($id) || is_string($id))
                ->values()
                ->all();

            if ($ids === []) {
                break;
            }

            $found = array_map(
                fn (mixed $value) => is_scalar($value) ? (string) $value : '',
                $owner->newQueryWithoutScopes()->whereIn($key, $ids)->pluck($key)->all(),
            );
            $gone = array_values(array_filter(
                $ids,
                fn (int|string $id) => ! in_array((string) $id, $found, true)
                    && ! $owner->newQueryWithoutScopes()->where($key, $id)->exists(),
            ));

            if ($gone !== []) {
                $rows = $this->query()->where('morphable_type', $type)->whereIn('morphable_id', $gone);
                $count += $delete ? $rows->delete() : $rows->count();
            }

            $last = end($ids);
        } while (count($ids) === $this->batch);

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
