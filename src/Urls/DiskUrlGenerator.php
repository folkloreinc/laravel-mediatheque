<?php

namespace Folklore\Mediatheque\Urls;

use DateTimeInterface;
use Folklore\Mediatheque\Contracts\Models\File;
use Folklore\Mediatheque\Contracts\UrlGenerator;
use Folklore\Mediatheque\Contracts\UrlSigner;
use Folklore\Mediatheque\Enums\Visibility;
use Folklore\Mediatheque\Exceptions\InvalidConfig;
use Folklore\Mediatheque\Support\MediathequeConfig;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Date;

/**
 * URLs of files on Laravel disks (docs/decisions/0007).
 *
 * - A public file gets its disk's URL.
 * - A private file only gets temporary URLs, signed by its disk: S3 and
 *   S3-compatible disks sign them, and local disks that serve their files
 *   (`'serve' => true`) sign a route that streams them. On a disk that can't
 *   sign URLs, a private file has no URL.
 * - A temporary URL that downloads its file asks S3 and S3-compatible disks
 *   for a `Content-Disposition` header (`ResponseContentDisposition`). A
 *   local disk's signed route has no such option: there, the URL shows the
 *   file.
 * - On a disk that `urls.signers` gives a `UrlSigner` (#129), a CDN that
 *   signs its own URLs, a temporary URL is the disk's public URL (its `url`,
 *   the CDN) signed by it, with the `Content-Disposition` of a download,
 *   whether or not the disk can sign URLs itself.
 *
 * @internal
 */
class DiskUrlGenerator implements UrlGenerator
{
    public function __construct(
        private readonly Filesystems $filesystems,
        private readonly MediathequeConfig $config,
    ) {}

    public function url(File $file): ?string
    {
        if ($file->visibility() === Visibility::Private) {
            return $this->temporaryUrl($file, Date::now()->addSeconds($this->config->temporaryTtl()));
        }

        $disk = $this->disk($file);
        $path = $file->path();

        return $disk !== null && $path !== null ? $disk->url($path) : null;
    }

    public function temporaryUrl(File $file, DateTimeInterface $expiration, bool|string $download = false): ?string
    {
        $download = Download::of($file, $download);
        $disk = $this->disk($file);
        $path = $file->path();

        if ($disk === null || $path === null) {
            return null;
        }

        $signer = $this->signer($file);
        if ($signer !== null) {
            return $signer->sign($disk->url($path), $expiration, $download?->contentDisposition());
        }

        if (! $disk->providesTemporaryUrls()) {
            return null;
        }

        $options = $download !== null && $disk instanceof AwsS3V3Adapter
            ? ['ResponseContentDisposition' => $download->contentDisposition()]
            : [];

        return $disk->temporaryUrl($path, $expiration, $options);
    }

    private function signer(File $file): ?UrlSigner
    {
        $class = $this->config->urlSigner((string) $file->source());

        if ($class === null) {
            return null;
        }

        $signer = app($class);

        return $signer instanceof UrlSigner ? $signer : throw InvalidConfig::at('urls.signers', sprintf('%s does not resolve to a %s', $class, UrlSigner::class));
    }

    private function disk(File $file): ?FilesystemAdapter
    {
        $source = $file->source();

        if ($file->isRemote() || $source === null) {
            return null;
        }

        $disk = $this->filesystems->disk($source);

        return $disk instanceof FilesystemAdapter ? $disk : null;
    }
}
