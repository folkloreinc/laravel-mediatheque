<?php

namespace Folklore\Mediatheque\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * An application's model keyed by uuid.
 *
 * @property string $id
 */
class Document extends Model
{
    protected $table = 'documents';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
