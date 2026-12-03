<?php

namespace Folklore\Mediatheque\Ingest;

use Folklore\Mediatheque\Contracts\Ingestor;
use Folklore\Mediatheque\Contracts\Models\File as FileContract;
use Folklore\Mediatheque\Contracts\Models\Media;
use Folklore\Mediatheque\Embeds\EmbedProviders;
use Folklore\Mediatheque\Enums\MediaStatus;
use Folklore\Mediatheque\Enums\ProbeKind;
use Folklore\Mediatheque\Enums\RejectionReason;
use Folklore\Mediatheque\Events\IngestRejected;
use Folklore\Mediatheque\Events\MediaCreated;
use Folklore\Mediatheque\Exceptions\FileRejected;
use Folklore\Mediatheque\Jobs\ProbeMedia;
use Folklore\Mediatheque\Metadata\MetadataKey;
use Folklore\Mediatheque\Support\MediathequeConfig;
use Folklore\Mediatheque\Support\Models;
use Folklore\Mediatheque\Support\Uid;
use Illuminate\Contracts\Bus\Dispatcher as Jobs;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * The ingest step every way in ends in (docs/decisions/0006).
 *
 * 1. The type comes from the mime sniffed from the content, never from the
 *    client's file name, extension or `Content-Type`. Files of mimes that a
 *    server could execute or a browser render as an active document are
 *    never stored, whatever the types allow.
 * 2. The type's maximum size; SVG files are sanitized, and the location is
 *    removed from images (GpsStripper), without re-encoding them. Steps 1
 *    and 2, and storing the file, are `IncomingFiles`, which the original
 *    replacer shares.
 * 3. The media is created in memory with its uid and the application's
 *    attributes, and the path formatter builds the original's path, with an
 *    extension derived from the detected mime.
 * 4. The original is stored, then the media and its original are saved in a
 *    transaction. If saving fails, the stored file is deleted: a rejected or
 *    failed ingest leaves neither a file nor a row.
 * 5. After the commit: `MediaCreated`, and the probe job.
 *
 * @internal
 */
class MediaIngestor implements Ingestor
{
    public function __construct(
        private readonly MediathequeConfig $config,
        private readonly IncomingFiles $incoming,
        private readonly PathFormatter $paths,
        private readonly Filesystems $filesystems,
        private readonly ConnectionResolverInterface $database,
        private readonly Events $events,
        private readonly Jobs $jobs,
        private readonly TransactionFiles $transactionFiles,
    ) {}

    public function ingest(Source $source, IngestOptions $options = new IngestOptions): Media
    {
        if ($source->kind === SourceKind::Embed) {
            return $this->storeEmbed($source, $options);
        }

        return $this->incoming->accept($source, fn (IncomingFile $file) => $this->store($file, $options));
    }

    private function store(IncomingFile $file, IngestOptions $options): Media
    {
        $source = $file->source;
        $visibility = $options->visibility ?? $this->config->defaultVisibility();
        $pipeline = $options->pipeline !== null ? $this->config->pipeline($options->pipeline)->name : null;
        $disk = $options->source !== null ? $this->config->disk('source', $options->source) : $this->config->defaultSource();
        $mime = $file->mime;
        $size = $file->size;
        $extension = $file->extension();
        $checksum = $file->checksum();

        $media = Models::media()::query()->getModel()->newInstance();
        $media->forceFill([
            ...$options->attributes,
            'uid' => Uid::generate($this->config->mediaPrefix()),
            'type' => $file->type->name,
            'name' => $options->name ?? $source->filename,
            'status' => MediaStatus::Pending,
            'visibility' => $visibility,
            'data' => $options->data === [] ? null : $options->data,
            'metadata' => IncomingFiles::metadata($file, $checksum),
        ]);

        $path = $this->paths->original($media, $extension);
        $filesystem = $this->filesystems->disk($disk);
        $this->incoming->write($file, $disk, $path, $visibility);

        try {
            $connection = $this->database->connection($media->getConnectionName());
            $connection->transaction(function () use ($connection, $filesystem, $media, $source, $disk, $path, $mime, $size, $checksum) {
                // When an application's transaction encloses the ingest, it can
                // still roll back the rows once this one commits: the file goes
                // with them
                $this->transactionFiles->deleteOnRollBack($connection, $filesystem, $path);

                $media->save();

                $original = Models::file()::query()->getModel()->newInstance();
                $original->forceFill([
                    'media_id' => $media->getKey(),
                    'handle' => FileContract::ORIGINAL,
                    'role' => FileContract::ORIGINAL,
                    'source' => $disk,
                    'path' => $path,
                    'name' => $source->filename,
                    'mime' => $mime,
                    'size' => $size,
                    'checksum' => $checksum,
                ])->save();

                $media->setRelation('mediaFiles', $media->newCollection([$original]));
                $original->setRelation('media', $media);
            });
        } catch (Throwable $exception) {
            $filesystem->delete($path);

            throw $exception;
        }

        $this->afterCommit($media, $pipeline);

        return $media;
    }

    /**
     * An embed (docs/decisions/0029): a media of its provider's `video` or
     * `audio` type whose original is remote, with the provider and the id the
     * URL names, and no file. The prober reads the rest. Nothing is requested
     * at ingest: the URL is only matched against the providers of the config.
     */
    private function storeEmbed(Source $source, IngestOptions $options): Media
    {
        $match = EmbedProviders::match((string) $source->url, $this->config->embedProviders());
        $type = $match !== null ? ($this->config->types()[$match->kind === ProbeKind::Audio ? 'audio' : 'video'] ?? null) : null;

        if ($match === null || $type === null) {
            $exception = FileRejected::because(
                $match === null ? RejectionReason::EmbedNotAllowed : RejectionReason::UnknownType,
                $match === null
                    ? sprintf('"%s" is not a page of an embed provider this application accepts.', $source->url)
                    : sprintf('No type of the config takes %s embeds.', $match->provider),
            );
            $this->events->dispatch(new IngestRejected($exception->reason, $exception->getMessage(), $source->url));

            throw $exception;
        }

        $visibility = $options->visibility ?? $this->config->defaultVisibility();
        $pipeline = $options->pipeline !== null ? $this->config->pipeline($options->pipeline)->name : null;

        $media = Models::media()::query()->getModel()->newInstance();
        $media->forceFill([
            ...$options->attributes,
            'uid' => Uid::generate($this->config->mediaPrefix()),
            'type' => $type->name,
            'name' => $options->name ?? $match->url,
            'status' => MediaStatus::Pending,
            'visibility' => $visibility,
            'data' => $options->data === [] ? null : $options->data,
            'metadata' => [
                MetadataKey::Provider->value => $match->provider,
                MetadataKey::ProviderId->value => $match->id,
                MetadataKey::ProviderUrl->value => $match->url,
            ],
        ]);

        $this->database->connection($media->getConnectionName())->transaction(function () use ($media, $match) {
            $media->save();

            $original = Models::file()::query()->getModel()->newInstance();
            $original->forceFill([
                'media_id' => $media->getKey(),
                'handle' => FileContract::ORIGINAL,
                'role' => FileContract::ORIGINAL,
                'name' => $match->url,
                'mime' => 'text/html',
                'provider' => $match->provider,
                'provider_ref' => $match->id,
                'metadata' => [MetadataKey::ProviderUrl->value => $match->url],
            ])->save();

            $media->setRelation('mediaFiles', $media->newCollection([$original]));
            $original->setRelation('media', $media);
        });

        $this->afterCommit($media, $pipeline);

        return $media;
    }

    /**
     * `MediaCreated` and the probe, once the media is committed: when the
     * application ingests inside its own transaction, after it commits.
     */
    private function afterCommit(Model&Media $media, ?string $pipeline): void
    {
        $created = function () use ($media, $pipeline) {
            $this->events->dispatch(new MediaCreated($media));
            $key = $media->getKey();
            if (is_int($key) || is_string($key)) {
                $this->jobs->dispatch(new ProbeMedia($key, $pipeline));
            }
        };

        $connection = $this->database->connection($media->getConnectionName());
        $connection instanceof Connection ? $connection->afterCommit($created) : $created();
    }
}
