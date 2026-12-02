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
 * keeps its usages. A type that resolves to no model, or whose table is
 * missing, is reported and its rows are left.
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
     * The rows whose owner no longer exists, by morph type, and the rows of
     * the types that resolve to no model, by type. Changes nothing.
     *
     * @return array{missing: array<string, int>, unresolved: array<string, int>}
     */
    public function inspect(): array
    {
        return $this->walk(false);
    }

    /**
     * Delete the rows whose owner no longer exists. Returns the same counts
     * as `inspect()`, the deleted rows by morph type. Running it again
     * deletes nothing more.
     *
     * @return array{missing: array<string, int>, unresolved: array<string, int>}
     */
    public function remove(): array
    {
        return $this->walk(true);
    }

    /**
     * @return array{missing: array<string, int>, unresolved: array<string, int>}
     */
    private function walk(bool $delete): array
    {
        $missing = [];
        $unresolved = [];

        foreach ($this->types() as $type) {
            $owner = self::owner($type);
            if ($owner === null) {
                $unresolved[$type] = $this->query()->where('morphable_type', $type)->count();

                continue;
            }

            $count = $this->missingOwners($type, $owner, $delete);
            if ($count > 0) {
                $missing[$type] = $count;
            }
        }

        return ['missing' => $missing, 'unresolved' => $unresolved];
    }

    /**
     * The rows of this type whose owner is missing, deleted when asked. The
     * owners' keys are read in batches, from the owner's own connection.
     */
    private function missingOwners(string $type, Model $owner, bool $delete): int
    {
        $count = 0;
        $last = null;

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
                fn (mixed $key) => is_scalar($key) ? (string) $key : '',
                $owner->newQueryWithoutScopes()->whereIn($owner->getKeyName(), $ids)->pluck($owner->getKeyName())->all(),
            );
            $gone = array_values(array_filter($ids, fn (int|string $id) => ! in_array((string) $id, $found, true)));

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
