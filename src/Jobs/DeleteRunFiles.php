<?php

namespace Folklore\Mediatheque\Jobs;

use Folklore\Mediatheque\Contracts\Models\PipelineRun;
use Folklore\Mediatheque\Support\MediathequeConfig;
use Folklore\Mediatheque\Support\Models;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Deletes the files under the prefixes of runs that no file records: the
 * outputs of renditions that are not kept (`keep: false`), which later
 * renditions read, and the outputs a run wrote without recording them (a
 * rendition whose next output failed to write, a run canceled while it
 * stored them). It runs when runs are pruned and when their media is
 * force-deleted (#183).
 *
 * A file that a file row records by the time the job runs is kept, and
 * running it twice changes nothing.
 *
 * @internal
 */
class DeleteRunFiles implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    private const int BATCH = 500;

    public int $tries;

    /**
     * @param  list<string>  $prefixes
     */
    public function __construct(
        public readonly string $disk,
        public readonly array $prefixes,
    ) {
        $config = app(MediathequeConfig::class);
        $this->tries = $config->jobsTries();
        $this->onConnection($config->jobsConnection());
        $this->onQueue($config->jobsQueue());
    }

    /**
     * The jobs that clean these runs' prefixes, by output disk. A run's
     * prefix is its own when one of its segments is the run's key, as
     * `run_path_format` makes it with `{run}`: the prefixes of runs that
     * `mediatheque:upgrade` converted from 1.x are the directories of their
     * files, which other files share, and are left alone.
     *
     * @param  iterable<PipelineRun>  $runs
     * @return list<self>
     */
    public static function forRuns(iterable $runs): array
    {
        $prefixes = [];
        foreach ($runs as $run) {
            $prefix = trim($run->pathPrefix(), '/');
            if ($run->key() !== '' && in_array($run->key(), explode('/', $prefix), true)) {
                $prefixes[$run->outputSource()][] = $prefix;
            }
        }

        $jobs = [];
        foreach ($prefixes as $disk => $paths) {
            $jobs[] = new self($disk, array_values(array_unique($paths)));
        }

        return $jobs;
    }

    public function handle(Filesystems $filesystems): void
    {
        $filesystem = $filesystems->disk($this->disk);

        foreach ($this->prefixes as $prefix) {
            if (trim($prefix, '/') === '') {
                continue;
            }

            $stored = $filesystem->allFiles($prefix);
            $recorded = [];
            foreach (array_chunk($stored, self::BATCH) as $paths) {
                $recorded = [...$recorded, ...Models::file()::query()
                    ->where('source', $this->disk)
                    ->whereIn('path', $paths)
                    ->pluck('path')
                    ->filter(fn (mixed $path) => is_string($path))
                    ->all()];
            }

            if ($recorded === []) {
                $filesystem->deleteDirectory($prefix);

                continue;
            }

            $unrecorded = array_values(array_diff($stored, $recorded));
            if ($unrecorded !== []) {
                $filesystem->delete($unrecorded);
            }
        }
    }
}
