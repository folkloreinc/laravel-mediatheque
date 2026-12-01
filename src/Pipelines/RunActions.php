<?php

namespace Folklore\Mediatheque\Pipelines;

use Folklore\Mediatheque\Contracts\Models\Media;
use Folklore\Mediatheque\Contracts\Models\PipelineRun as PipelineRunContract;
use Folklore\Mediatheque\Contracts\Recorder;
use Folklore\Mediatheque\Enums\JobStatus;
use Folklore\Mediatheque\Enums\MediaStatus;
use Folklore\Mediatheque\Enums\PipelineStatus;
use Folklore\Mediatheque\Jobs\ProbeMedia;
use Folklore\Mediatheque\Metadata\MetadataKey;
use Folklore\Mediatheque\Models\PipelineRun;
use Folklore\Mediatheque\Support\MediathequeConfig;
use Folklore\Mediatheque\Support\Models;
use Folklore\Mediatheque\Transcoders\TranscoderManager;
use Illuminate\Contracts\Bus\Dispatcher as Jobs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Retry, cancel and refresh runs, and probe media again, on the Eloquent
 * models (docs/decisions/0017). The dashboard and the commands act through
 * these, by way of the Mediatheque contract.
 *
 * Each action reads the run again, so it acts on its current state, and
 * does nothing to a run that has ended (but retry, which needs one).
 */
class RunActions
{
    public function __construct(
        private readonly PipelineRunner $runner,
        private readonly TranscoderManager $transcoders,
        private readonly MediathequeConfig $config,
        private readonly Recorder $recorder,
        private readonly Jobs $jobs,
    ) {}

    /**
     * A new run of the failed and canceled renditions of a run that ended,
     * forced, so a rendition that still has a file from an earlier run is
     * produced again. Renditions the pipeline doesn't have any more, and
     * those a later run of the pipeline completed, are left out. The new run
     * has the options of the run it retries (docs/decisions/0027), and its
     * embed's import (docs/decisions/0030).
     */
    public function retry(PipelineRunContract $run): ?PipelineRunContract
    {
        $run = $this->fresh($run);

        if ($run === null || ! $run->status()->isFinal() || $run->name() === PipelineDefinition::PROBE) {
            return null;
        }

        $media = $run->media();
        if ($this->hasRunInProgress($media, $run->name())) {
            return null;
        }

        $pipeline = $this->config->pipeline($run->name());
        $produced = $media instanceof Model ? $this->producedSince($media, $run) : [];
        $renditions = [];
        foreach ($run->jobs() as $job) {
            $name = $job->rendition()->name;
            if (in_array($job->status(), [JobStatus::Failed, JobStatus::Canceled], true) && $pipeline->rendition($name) !== null && ! in_array($name, $produced, true)) {
                $renditions[] = $name;
            }
        }

        if ($renditions === []) {
            return null;
        }

        $options = array_filter($run->runOptions(), fn (string $name) => $pipeline->rendition($name) !== null, ARRAY_FILTER_USE_KEY);

        // An embed's import keeps its mode (docs/decisions/0030)
        $import = $run->embedImport();

        return $this->runner->run($media, $run->name(), $renditions, force: true, options: $options, context: $import !== null ? ['import' => $import] : []);
    }

    /**
     * The renditions that later runs of the same pipeline completed: a run
     * retried once, or run again, has nothing left to retry for them.
     *
     * @return list<string>
     */
    private function producedSince(Model&Media $media, PipelineRun $run): array
    {
        $names = [];
        foreach ($this->runs($media, $run->name())->where('id', '>', $run->getKey())->with('pipelineJobs')->get() as $later) {
            foreach ($later->jobs() as $job) {
                if ($job->status() === JobStatus::Completed) {
                    $names[] = $job->rendition()->name;
                }
            }
        }

        return $names;
    }

    /**
     * A probe that runs in the application's queue is canceled through the
     * recorder; one pending with its driver can't be.
     */
    public function cancel(PipelineRunContract $run): bool
    {
        $run = $this->fresh($run);

        if ($run === null || $run->status()->isFinal()) {
            return false;
        }

        if ($run->name() === PipelineDefinition::PROBE) {
            if ($run->externalId() !== null) {
                return false;
            }

            foreach ($run->jobs() as $job) {
                $this->recorder->canceled($job);
            }

            return true;
        }

        $transcoder = $this->transcoders->driver($run->transcoder());
        if (! $transcoder->capabilities()->cancel) {
            return false;
        }

        $transcoder->cancel($run);

        return true;
    }

    public function refresh(PipelineRunContract $run): bool
    {
        $run = $this->fresh($run);

        if ($run === null || $run->status()->isFinal() || $run->name() === PipelineDefinition::PROBE) {
            return false;
        }

        $transcoder = $this->transcoders->driver($run->transcoder());
        if (! $transcoder->capabilities()->refresh) {
            return false;
        }

        $transcoder->refresh($run);

        return true;
    }

    /**
     * A media whose probe failed is `failed` and has no `kind`: every probe
     * that completes writes one. It goes back to `pending`, and its probe is
     * queued with the pipeline its last probe was to start. The status moves
     * in one conditional update, so a second call finds it `pending` and
     * queues nothing.
     */
    public function probeAgain(Media $media): bool
    {
        if (! $media instanceof Model || $media->status() !== MediaStatus::Failed || $media->metadata(MetadataKey::Kind->value) !== null) {
            return false;
        }

        $key = $media->getKey();
        if (! is_int($key) && ! is_string($key)) {
            return false;
        }

        // Only one call moves the media out of `failed`, so two requests queue one probe
        $claimed = $media->newQueryWithoutScopes()
            ->whereKey($key)
            ->where('status', MediaStatus::Failed)
            ->update(['status' => MediaStatus::Pending]);
        if ($claimed === 0) {
            return false;
        }

        $last = $this->runs($media, PipelineDefinition::PROBE)->latest('id')->first();

        $media->forceFill(['status' => MediaStatus::Pending])->syncOriginalAttribute('status');
        $this->jobs->dispatch(new ProbeMedia($key, $last instanceof PipelineRun ? $last->nextPipeline() : null));

        return true;
    }

    /**
     * The run with its jobs, as they are now.
     */
    private function fresh(PipelineRunContract $run): ?PipelineRun
    {
        $fresh = Models::pipelineRun()::query()->where('uid', $run->key())->with('pipelineJobs')->first();

        return $fresh instanceof PipelineRun ? $fresh : null;
    }

    private function hasRunInProgress(Media $media, string $pipeline): bool
    {
        return $media instanceof Model
            && $this->runs($media, $pipeline)->whereIn('status', [PipelineStatus::Pending, PipelineStatus::Running])->exists();
    }

    /**
     * @return Builder<Model&PipelineRunContract>
     */
    private function runs(Model&Media $media, string $pipeline): Builder
    {
        return Models::pipelineRun()::query()
            ->where('pipelinable_type', $media->getMorphClass())
            ->where('pipelinable_id', $media->getKey())
            ->where('name', $pipeline);
    }
}
