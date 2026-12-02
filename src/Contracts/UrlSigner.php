<?php

namespace Folklore\Mediatheque\Contracts;

use DateTimeInterface;

/**
 * Signs URLs for CDNs that sign their own (docs/decisions/0007, #129). The
 * application writes the one for its CDN and sets it for a disk in
 * `urls.signers`: the UrlGenerator then gives the temporary URLs of that
 * disk's files as the disk's public URL (its `url`, the CDN) signed by it,
 * instead of the disk's own signing.
 */
interface UrlSigner
{
    /**
     * A URL that stops working after the expiration.
     *
     * @param  string  $url  The file's URL on the disk's `url`, unsigned. On a disk without `url`, it is what the disk's `url()` gives: a local disk's is a relative path (`/storage/…`)
     * @param  string|null  $contentDisposition  The `Content-Disposition` header a URL that downloads its file asks for (`attachment; filename="…"; filename*=UTF-8''…`), or null to show the file. A CDN that can't set it ignores it: the URL then shows the file
     */
    public function sign(string $url, DateTimeInterface $expiration, ?string $contentDisposition = null): string;
}
