<?php

namespace Folklore\Mediatheque\Contracts;

use Closure;
use Folklore\Mediatheque\Contracts\Models\Media;
use Folklore\Mediatheque\Contracts\Models\PipelineRun;
use Folklore\Mediatheque\Enums\ImportMode;
use Folklore\Mediatheque\Enums\Visibility;
use Folklore\Mediatheque\Exceptions\FileRejected;
use Folklore\Mediatheque\Ingest\IngestOptions;
use Folklore\Mediatheque\Ingest\Source;
use Folklore\Mediatheque\References\MediaReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

/**
 * The package's entry point, behind the `Mediatheque` facade.
 */
interface Mediatheque
{
    /**
     * Ingest a file: an uploaded file, a local path, a stream, or a Source
     * (`Source::disk()`, `Source::url()`). See Ingestor.
     *
     * @param  UploadedFile|Source|string|resource  $source
     * @param  array<string, mixed>  $data  The media's application data
     * @param  array<string, mixed>  $attributes  Columns of the application's media model, such as a tenant id, set before the path is built
     *
     * @throws FileRejected
     */
    public function ingest(
        mixed $source,
        ?Visibility $visibility = null,
        ?string $pipeline = null,
        ?string $name = null,
        array $data = [],
        array $attributes = [],
    ): Media;

    /**
     * Replace a media's original with another file (docs/decisions/0019).
     * `$source` takes what ingest() takes, and the file is validated by the
     * same rules: a file ingest would refuse throws FileRejected, and
     * nothing changes.
     *
     * - The media keeps its uid, visibility, application data and
     *   attributes, its usages, and its name unless `$options` names it. Of
     *   the options, only `name`, `pipeline` and `source` are read: the
     *   disk is the current original's by default.
     * - Its original, with its mime, size and checksum, and its metadata are
     *   the new file's. It goes back to `pending`: it is probed again, then
     *   its pipeline runs, `$options->pipeline` or the one it ran before.
     * - Its renditions are removed, and their files deleted in a queued job
     *   once the new original is stored. Its runs that haven't ended are
     *   canceled, through their transcoder when it can, and their late
     *   results are ignored.
     * - A file of another type is refused (`RejectionReason::TypeChanged`),
     *   so references keep a media of the same kind, unless
     *   `$allowTypeChange` is set.
     * - `OriginalReplaced` is dispatched, with the previous and the new
     *   checksum.
     * - Safe to retry: replacing an original with the same file stores
     *   nothing, cancels nothing and runs nothing again. Only a name given
     *   in `$options` is applied.
     *
     * @param  UploadedFile|Source|string|resource  $source
     *
     * @throws FileRejected
     */
    public function replaceOriginal(Media $media, mixed $source, ?IngestOptions $options = null, bool $allowTypeChange = false): Media;

    /**
     * Change a media's visibility (docs/decisions/0007). False when it has
     * this visibility already: nothing changes, and nothing is dispatched.
     *
     * - The media has its new visibility at once, so `url()` gives
     *   temporary URLs of a media made private before its files follow.
     * - Its stored files, the original and the renditions, follow in a
     *   queued job, which applies the media's visibility when it runs: a
     *   later change wins, and a retried job changes nothing.
     * - The files of a run in progress get it when the run records them.
     * - `MediaVisibilityChanged` is dispatched, with the previous and the
     *   new visibility.
     */
    public function setVisibility(Media $media, Visibility $visibility): bool;

    /**
     * A media by reference: `media://med_…`, `medias://123` (1.x), or a uid.
     * Null when it doesn't exist or is deleted.
     */
    public function resolve(MediaReference|string $reference): ?Media;

    /**
     * Many references at once, in one query per form. Keyed by the reference
     * as given; references that don't resolve are missing.
     *
     * @param  iterable<MediaReference|string>  $references
     * @return Collection<string, Media>
     */
    public function resolveMany(iterable $references): Collection;

    /**
     * Run a pipeline on a media: its type's pipeline by default. Only the
     * renditions that are missing, failed or changed are produced, unless
     * `$force` is set. Returns null when there is nothing to produce.
     *
     * `$options` are options of this run, keyed by rendition name: they
     * replace the rendition's options of the same name, are part of its
     * definition hash, and are recorded in the run, so retry() reproduces
     * them (docs/decisions/0027). A key that is not a rendition of the
     * pipeline, an option named like a rendition's own keys (`op`, `from`,
     * `when`, `keep`, `queue`, `role`) or a value JSON can't hold throws
     * InvalidPipeline.
     *
     * @param  list<string>|null  $renditions  Only these renditions (and those they read from)
     * @param  array<string, array<string, mixed>>  $options
     *
     * @phpstan-impure
     */
    public function runPipeline(Media $media, ?string $pipeline = null, ?array $renditions = null, bool $force = false, array $options = []): ?PipelineRun;

    /**
     * Import the file of an embed, its own video or audio, with the import
     * pipeline (`mediatheque.embeds.import_pipeline`, or `$pipeline`), whose
     * rendition of `embed.download` downloads it (docs/decisions/0030). With
     * `ImportMode::Rendition`, the file is a rendition of the embed. With
     * `ImportMode::ReplaceOriginal`, it replaces the embed's original once
     * downloaded: the media becomes an ordinary video or audio. Whether the
     * application may download it (its rights, its user's account) is the
     * application's to check. Throws for a media that isn't an embed, and
     * without an import pipeline.
     *
     * @phpstan-impure
     */
    public function importEmbed(Media $media, ImportMode $mode = ImportMode::Rendition, ?string $pipeline = null): ?PipelineRun;

    /**
     * Retry a run that ended: a new run of its failed and canceled
     * renditions, produced again even if a file exists for them
     * (docs/decisions/0012, 0017). Null when the run hasn't ended, has
     * nothing to retry, or when its media already has a run of the same
     * pipeline in progress. A rendition that a later run of the pipeline
     * completed is not retried: retrying twice creates one run. A probe is
     * retried with probeAgain().
     *
     * @phpstan-impure
     */
    public function retry(PipelineRun $run): ?PipelineRun;

    /**
     * Cancel a run that hasn't ended, through its transcoder's `cancel`
     * capability. False when the run has ended or can't be canceled.
     */
    public function cancel(PipelineRun $run): bool;

    /**
     * Ask the run's transcoder for its state, through its `refresh`
     * capability. False when the run has ended or can't be refreshed.
     */
    public function refresh(PipelineRun $run): bool;

    /**
     * Probe a media whose probe failed again: it is `pending` until the new
     * probe completes, then its pipeline runs, the one ingest chose. False
     * for a media that isn't `failed`, or that was probed.
     */
    public function probeAgain(Media $media): bool;

    /**
     * Narrow what monitoring reads (docs/decisions/0017): the closure
     * receives a query of media, with the kind `media`, without the
     * application's global scopes. Runs and renditions are narrowed through
     * their media. Null removes the scope.
     *
     * The scope lasts as long as the request or the job that sets it: set
     * it in a middleware, or where each job starts, never once at boot for
     * a long-lived worker.
     *
     * @param  (Closure(Builder<covariant Model>, string): mixed)|null  $scope
     */
    public function monitoringScope(?Closure $scope): void;
}
