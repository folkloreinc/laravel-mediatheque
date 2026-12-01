<?php

namespace Folklore\Mediatheque\Ingest\Url;

use Folklore\Mediatheque\Enums\RejectionReason;
use Folklore\Mediatheque\Exceptions\FileRejected;

/**
 * A URL import that couldn't be downloaded (`unreadable`), with the HTTP
 * status that answered it, if any.
 */
class UrlUnreadable extends FileRejected
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct(RejectionReason::Unreadable, $message);
    }
}
