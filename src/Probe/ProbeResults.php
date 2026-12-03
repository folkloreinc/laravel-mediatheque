<?php

namespace Folklore\Mediatheque\Probe;

use Folklore\Mediatheque\Contracts\Models\Media;
use Folklore\Mediatheque\Enums\MediaStatus;
use Folklore\Mediatheque\Events\MediaFailed;
use Folklore\Mediatheque\Events\MediaProbed;
use Folklore\Mediatheque\Events\MediaReady;
use Folklore\Mediatheque\Metadata\MetadataKey;
use Folklore\Mediatheque\Pipelines\PipelineRunner;
use Folklore\Mediatheque\Support\MediathequeConfig;
use Folklore\Mediatheque\Transcoders\TranscoderError;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;

/**
 * Stores the outcome of a media's probe (docs/decisions/0012, 0014): from
 * the probe job, or from the recorder when a pending probe completes.
 *
 * - Done: the metadata goes to the media, the dimensions and duration to its
 *   original, with an image's EXIF orientation in its metadata, and the media moves to `processing` (`MediaProbed`), or to
 *   `ready` (`MediaReady`) when its pipeline has no main rendition, or one
 *   whose condition the probe doesn't match: the media plays its original.
 *   Then its pipeline starts: the one ingest chose, or its type's, unless
 *   the probe matches the condition of none of its renditions (a JPEG in
 *   the `image` pipeline, whose `web` rendition is for HEIC).
 * - Failed: the media is `failed` (`MediaFailed`).
 *
 * Only a `pending` media is updated, and the status moves in one
 * conditional update, so a repeated or concurrent probe changes nothing.
 *
 * @internal
 */
class ProbeResults
{
    public function __construct(
        private readonly Dispatcher $events,
        private readonly MediathequeConfig $config,
        private readonly PipelineRunner $runner,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata  Canonical keys, with a kind
     * @param  string|null  $pipeline  The pipeline ingest chose; the type's by default
     */
    public function done(Model&Media $media, array $metadata, ?string $pipeline = null): void
    {
        if (! $this->claim($media, MediaStatus::Processing)) {
            return;
        }

        $original = $media->original();
        if ($original instanceof Model) {
            $orientation = self::int($metadata[MetadataKey::Orientation->value] ?? null);

            $original->forceFill(array_filter([
                'width' => self::int($metadata[MetadataKey::Width->value] ?? null),
                'height' => self::int($metadata[MetadataKey::Height->value] ?? null),
                'duration' => self::float($metadata[MetadataKey::Duration->value] ?? null),
                'bitrate' => self::int($metadata[MetadataKey::Bitrate->value] ?? null),
                'metadata' => $orientation !== null ? [...$original->metadata(), MetadataKey::Orientation->value => $orientation] : null,
            ], fn (int|float|array|null $value) => $value !== null))->save();
        }

        // An embed has no file for the type's pipeline: it runs the embeds' one, or none (docs/decisions/0029)
        $definition = match (true) {
            $pipeline !== null => $this->config->pipeline($pipeline),
            $original?->isRemote() === true => $this->config->embedPipeline(),
            default => $this->config->pipelineOfType($media->type()),
        };
        $probed = [...$media->metadata(), ...$metadata];
        $main = $definition?->mainRendition();
        $ready = $main === null || ! $main->when->matches($probed);

        $media->forceFill([
            'metadata' => $probed,
            'status' => MediaStatus::Processing,
        ])->save();

        $this->events->dispatch(new MediaProbed($media, $metadata));

        if ($ready && $media->status() === MediaStatus::Processing) {
            $media->forceFill(['status' => MediaStatus::Ready])->save();
            $this->events->dispatch(new MediaReady($media));
        }

        if ($definition !== null && $definition->appliesTo($probed)) {
            $this->runner->run($media, $definition->name);
        }
    }

    public function failed(Model&Media $media, TranscoderError $error): void
    {
        if (! $this->claim($media, MediaStatus::Failed)) {
            return;
        }

        $this->events->dispatch(new MediaFailed($media, $error));
    }

    /**
     * Moves a `pending` media to this status in one conditional update, read
     * from the database rather than from the model: of two outcomes for the
     * same media, only the first one stores its results and starts the
     * pipeline.
     */
    private function claim(Model&Media $media, MediaStatus $status): bool
    {
        if ($media->status() !== MediaStatus::Pending) {
            return false;
        }

        $claimed = $media->newQueryWithoutScopes()
            ->whereKey($media->getKey())
            ->where('status', MediaStatus::Pending)
            ->update(['status' => $status]);

        if ($claimed === 0) {
            return false;
        }

        $media->forceFill(['status' => $status])->syncOriginalAttribute('status');

        return true;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private static function float(mixed $value): ?float
    {
        return is_int($value) || is_float($value) ? (float) $value : null;
    }
}
