<?php

namespace Folklore\JsonData;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A stand-in for laravel-json-data's cast, which the package doesn't require:
 * the upgrade only checks whether a model's cast is this class.
 */
class JsonDataCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return is_string($value) ? json_decode($value, true) : $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return is_null($value) ? null : json_encode($value);
    }
}
