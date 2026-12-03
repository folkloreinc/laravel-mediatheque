<?php

namespace Folklore\Mediatheque\Transcoders\Ffmpeg\Operations;

use finfo;
use Folklore\Mediatheque\Embeds\EmbedProviders;
use Folklore\Mediatheque\Enums\RejectionReason;
use Folklore\Mediatheque\Enums\TranscoderErrorCode;
use Folklore\Mediatheque\Exceptions\FileRejected;
use Folklore\Mediatheque\Ingest\Url\UrlDownloader;
use Folklore\Mediatheque\Ingest\Url\UrlPolicy;
use Folklore\Mediatheque\Ingest\Url\UrlUnreadable;
use Folklore\Mediatheque\Metadata\MetadataKey;
use Folklore\Mediatheque\Pipelines\Rendition;
use Folklore\Mediatheque\Support\MediathequeConfig;
use Folklore\Mediatheque\Transcoders\Ffmpeg\LocalOutput;
use Folklore\Mediatheque\Transcoders\Ffmpeg\Operation;
use Folklore\Mediatheque\Transcoders\Ffmpeg\OperationContext;
use Folklore\Mediatheque\Transcoders\Ffmpeg\OperationFailed;
use Folklore\Mediatheque\Transcoders\Ffmpeg\ReadsNoFile;
use Imagick;
use ImagickException;
use RuntimeException;

/**
 * `embed.thumbnail`: an embed's thumbnail, as its provider gives it
 * (`thumbnail_url`, from the probe), for the renditions that read from it:
 * an `image.convert` with `from` makes its poster (docs/decisions/0031).
 *
 * - It downloads only from the provider's thumbnail domains, over https,
 *   without following redirects, up to 20 MB, within `embeds.timeout`,
 *   through the downloader of URL imports and its guard: public addresses
 *   only, and the connection pinned to the address checked.
 * - The file is typed by its content: a JPEG is kept as it is; a PNG, WebP
 *   or GIF is converted to JPEG with Imagick; anything else fails.
 * - An embed without a thumbnail fails with `provider_unavailable`, as
 *   Eclair's operation does.
 *
 * @internal
 */
class EmbedThumbnail implements Operation, ReadsNoFile
{
    /** The largest thumbnail, in bytes. */
    public const int MAX_SIZE = 20 * 1024 * 1024;

    private const array CONVERTED = ['image/png', 'image/webp', 'image/gif'];

    public function __construct(
        private readonly UrlDownloader $urls,
        private readonly MediathequeConfig $config,
    ) {}

    public function extension(Rendition $rendition): string
    {
        return 'jpg';
    }

    public function run(OperationContext $context): array
    {
        $provider = $context->metadata[MetadataKey::Provider->value] ?? null;
        $url = $context->metadata[MetadataKey::ThumbnailUrl->value] ?? null;
        if (! is_string($provider) || ! is_string($url) || $url === '') {
            throw OperationFailed::because(TranscoderErrorCode::ProviderUnavailable, 'The embed\'s provider gives no thumbnail.');
        }
        if (! EmbedProviders::isThumbnail($provider, $url)) {
            throw OperationFailed::because(TranscoderErrorCode::UnsupportedInput, sprintf('The thumbnail is not on a domain of %s\'s.', $provider));
        }

        $download = $context->outputDirectory.'/download';
        $this->download($provider, $url, $download);

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($download);
        $output = $context->outputDirectory.'/'.$context->rendition->name.'.jpg';
        if ($mime === 'image/jpeg') {
            rename($download, $output);
        } elseif (in_array($mime, self::CONVERTED, true)) {
            $this->toJpeg($download, $output);
        } else {
            throw OperationFailed::because(TranscoderErrorCode::ProviderFailed, sprintf('The thumbnail is not an image (%s).', $mime));
        }
        ($context->progress)(1.0);

        return [new LocalOutput($output, 'image/jpeg')];
    }

    /**
     * Download the thumbnail behind the guard of URL imports
     * (docs/decisions/0032): public addresses only, pinned, on the
     * provider's thumbnail domains, without redirects.
     */
    private function download(string $provider, string $url, string $path): void
    {
        $timeout = $this->config->embedTimeout();
        $policy = new UrlPolicy(
            hosts: EmbedProviders::THUMBNAIL_DOMAINS[$provider] ?? [],
            redirects: 0,
            timeout: $timeout,
            connectTimeout: $timeout,
            maxSize: self::MAX_SIZE,
        );

        try {
            $this->urls->download($url, $policy, self::MAX_SIZE, $path);
        } catch (FileRejected $exception) {
            throw match (true) {
                $exception->reason === RejectionReason::TooLarge => OperationFailed::because(TranscoderErrorCode::LimitExceeded, 'The thumbnail is larger than '.self::MAX_SIZE.' bytes.'),
                $exception instanceof UrlUnreadable && in_array($exception->status, [404, 410], true) => OperationFailed::because(TranscoderErrorCode::ProviderUnavailable, sprintf('The thumbnail answered %d.', $exception->status)),
                default => OperationFailed::because(TranscoderErrorCode::ProviderFailed, 'The thumbnail can\'t be downloaded: '.$exception->getMessage()),
            };
        }
    }

    private function toJpeg(string $input, string $output): void
    {
        if (! class_exists(Imagick::class)) {
            // The server is missing an extension: the job is retried once it is fixed
            throw new RuntimeException('The embed.thumbnail operation needs the imagick extension for a thumbnail that isn\'t a JPEG.');
        }

        try {
            $image = new Imagick;
            $image->readImage($input);
            $image->setFirstIterator();
            $frame = $image->getImage();
            $image->clear();
            if ($frame->getImageAlphaChannel()) {
                $frame->setImageBackgroundColor('white');
                $frame = $frame->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            }
            $frame->setImageFormat('jpeg');
            $frame->setImageCompressionQuality(90);
            $frame->writeImage($output);
            $frame->clear();
        } catch (ImagickException $exception) {
            throw OperationFailed::because(TranscoderErrorCode::ProviderFailed, 'ImageMagick can\'t read the thumbnail: '.$exception->getMessage());
        }
    }
}
