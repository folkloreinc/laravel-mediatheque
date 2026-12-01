<?php

namespace App\Models;

use Folklore\JsonData\JsonDataCast;
use Illuminate\Database\Eloquent\Model;

/**
 * An application's model whose JSON data laravel-json-data manages.
 */
class Page extends Model
{
    protected $table = 'pages';

    protected $casts = [
        'data' => JsonDataCast::class.':page',
    ];
}
