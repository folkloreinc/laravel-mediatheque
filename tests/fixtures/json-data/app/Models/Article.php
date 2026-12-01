<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An application's model with a plain JSON column.
 */
class Article extends Model
{
    protected $table = 'articles';

    protected $casts = [
        'data' => 'array',
    ];
}
