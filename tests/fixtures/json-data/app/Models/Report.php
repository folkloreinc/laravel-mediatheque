<?php

namespace App\Models;

use Folklore\JsonData\JsonDataCast;
use Illuminate\Database\Eloquent\Model;

/**
 * An application's model that can't be built without arguments.
 */
class Report extends Model
{
    protected $casts = [
        'data' => JsonDataCast::class,
    ];

    public function __construct(public readonly string $period)
    {
        parent::__construct();
    }
}
