<?php

namespace Folklore\Mediatheque\Console;

use Folklore\Mediatheque\Contracts\Models\PipelineRun;
use Folklore\Mediatheque\Enums\PipelineStatus;
use Folklore\Mediatheque\Jobs\DeleteRunFiles;
use Folklore\Mediatheque\Support\MediathequeConfig;
use Folklore\Mediatheque\Support\Models;
use Folklore\Mediatheque\Support\OwnerlessUsages;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Deletes what the package keeps only for a while (docs/architecture.md,
 * docs/decisions/0017), in batches, so a large table isn't locked:
 *
 * - media soft-deleted more than `prune.after_days` ago are force-deleted,
 *   and their stored files deleted in a queued job. A media in use is never
 *   soft-deleted, so none of them is in use;
 * - runs that ended more than `prune.runs_after_days` ago are deleted with
 *   their renditions, except each media's last run of each pipeline, so a
 *   media's history always shows why it is in its current state;
 * - with `--usages`, the usages of models that no longer exist (rows that
 *   an import or a raw delete left, #149), which would keep their media in
 *   use for ever.
 *
 * The application schedules it. Running it again deletes nothing more.
 *
 * @internal
 */
#[AsCommand(name: 'mediatheque:prune')]
class PruneCommand extends Command
{
    private const int BATCH = 200;

    protected $signature = 'mediatheque:prune
                            {--usages : Also delete the usages of models that no longer exist}
                            {--accept-missing-owner-type=* : With --usages, a morph type whose usages are deleted even when none of its models exists}
                            {--dry-run : List what would be deleted, and delete nothing}';

    protected $description = 'Force-delete media deleted long ago, and delete old pipeline runs';

    public function handle(MediathequeConfig $config): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $mediaDays = $config->pruneAfterDays();
        $runDays = $config->pruneRunsAfterDays();

        $media = $mediaDays !== null ? $this->pruneMedia($mediaDays, $dryRun) : null;
        $runs = $runDays !== null ? $this->pruneRuns($runDays, $dryRun) : null;

        $verb = $dryRun ? 'Would delete' : 'Deleted';
        $this->components->twoColumnDetail(
            $verb.' media deleted more than '.($mediaDays ?? '—').' days ago',
            $media === null ? 'off' : (string) $media,
        );
        $this->components->twoColumnDetail(
            $verb.' runs ended more than '.($runDays ?? '—').' days ago',
            $runs === null ? 'off' : (string) $runs,
        );

        if ($this->option('usages')) {
            $accepted = array_values(array_filter((array) $this->option('accept-missing-owner-type'), 'is_string'));
            $usages = $dryRun ? OwnerlessUsages::make(self::BATCH)->inspect() : OwnerlessUsages::make(self::BATCH)->remove($accepted);
            $refused = array_values(array_diff($usages['refused'], $accepted));
            $this->components->twoColumnDetail($verb.' usages of models that no longer exist', (string) array_sum(array_diff_key($usages['missing'], array_flip($refused))));
            foreach ($usages['missing'] as $type => $count) {
                $this->components->twoColumnDetail('  '.$type, sprintf('%d of %d rows', $count, $usages['rows'][$type] ?? $count).(in_array($type, $refused, true) ? ', left' : ''));
            }
            if ($refused !== []) {
                $this->components->warn(sprintf('No model exists for any usage of %s: they are left. Check that the type still names the models that wrote them, then pass --accept-missing-owner-type with it.', implode(', ', $refused)));
            }
            foreach ($usages['unverifiable'] as $type => $count) {
                $this->components->warn(sprintf('%d usages of %s have ids its key can\'t hold: they are left.', $count, $type));
            }
            foreach ($usages['unresolved'] as $type => $count) {
                $this->components->warn(sprintf('%d usages of %s, which is no model, are left.', $count, $type));
            }
        }

        return self::SUCCESS;
    }

    private function pruneMedia(int $days, bool $dryRun): int
    {
        $query = Models::media()::query()
            ->withoutGlobalScopes()
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '<', Date::now()->subDays($days));

        if ($dryRun) {
            $count = $query->count();
            $uids = array_values(array_filter($query->clone()->orderBy('id')->limit(50)->pluck('uid')->all(), 'is_string'));
            if ($uids !== []) {
                $this->components->bulletList($count > count($uids) ? [...$uids, '…'] : $uids);
            }

            return $count;
        }

        $deleted = 0;
        $query->chunkById(self::BATCH, function (Collection $media) use (&$deleted) {
            foreach ($media as $model) {
                $model->forceDelete();
                $deleted++;
            }
        });

        return $deleted;
    }

    private function pruneRuns(int $days, bool $dryRun): int
    {
        $model = Models::pipelineRun()::query()->getModel();
        $query = $model->newQueryWithoutScopes()
            ->whereIn('status', array_map(fn (PipelineStatus $status) => $status->value, array_filter(PipelineStatus::cases(), fn (PipelineStatus $status) => $status->isFinal())))
            ->where('ended_at', '<', Date::now()->subDays($days));

        $deleted = 0;
        $query->chunkById(self::BATCH, function (Collection $runs) use ($model, $dryRun, &$deleted) {
            $old = array_diff($runs->modelKeys(), $this->lastRuns($model, $runs->pluck('pipelinable_id')->unique()->values()->all()));
            $deleted += count($old);

            if (! $dryRun && $old !== []) {
                // Files keep their rendition when it is pruned, without its job
                Models::file()::query()
                    ->whereIn('pipeline_job_id', Models::pipelineJob()::query()->select('id')->whereIn('pipeline_id', $old))
                    ->update(['pipeline_job_id' => null]);
                Models::pipelineJob()::query()->whereIn('pipeline_id', $old)->delete();
                $model->newQueryWithoutScopes()->whereKey($old)->delete();
                // What the runs wrote without recording it (#183)
                foreach (DeleteRunFiles::forRuns($runs->filter(fn (PipelineRun $run) => in_array($run->getKey(), $old, true))->all()) as $job) {
                    app(Dispatcher::class)->dispatch($job->afterCommit());
                }
            }
        });

        return $deleted;
    }

    /**
     * The last run of each pipeline of these media.
     *
     * @param  array<int, mixed>  $media  The media's keys
     * @return array<int, int|string>
     */
    private function lastRuns(Model $model, array $media): array
    {
        return $model->newQueryWithoutScopes()
            ->toBase()
            ->selectRaw('max(id) as last')
            ->whereIn('pipelinable_id', $media)
            ->groupBy('pipelinable_type', 'pipelinable_id', 'name')
            ->pluck('last')
            ->filter(fn (mixed $key) => is_int($key) || is_string($key))
            ->values()
            ->all();
    }
}
