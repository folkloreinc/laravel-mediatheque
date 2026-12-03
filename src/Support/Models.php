<?php

namespace Folklore\Mediatheque\Support;

use Folklore\Mediatheque\Models\File;
use Folklore\Mediatheque\Models\Media;
use Folklore\Mediatheque\Models\PipelineJob;
use Folklore\Mediatheque\Models\PipelineRun;

/**
 * The model classes set in `config('mediatheque.models')`, and the tables of
 * the package. Package code creates and queries models through these, never
 * through the package's own classes: each is the package's model or one that
 * extends it, which the provider checks when it boots (`check()`).
 */
final class Models
{
    /**
     * @return class-string<Media>
     */
    public static function media(): string
    {
        return self::config()->model('media', Media::class);
    }

    /**
     * @return class-string<File>
     */
    public static function file(): string
    {
        return self::config()->model('file', File::class);
    }

    /**
     * @return class-string<PipelineRun>
     */
    public static function pipelineRun(): string
    {
        return self::config()->model('pipeline_run', PipelineRun::class);
    }

    /**
     * @return class-string<PipelineJob>
     */
    public static function pipelineJob(): string
    {
        return self::config()->model('pipeline_job', PipelineJob::class);
    }

    /**
     * Check the four models, so that a mistake shows when the application
     * boots rather than on the first media it handles.
     *
     * @internal Called by the provider
     */
    public static function check(): void
    {
        self::media();
        self::file();
        self::pipelineRun();
        self::pipelineJob();
    }

    /**
     * A table of the package, with the configured prefix.
     *
     * @internal
     */
    public static function table(string $name): string
    {
        return self::config()->tablePrefix().$name;
    }

    private static function config(): MediathequeConfig
    {
        return app(MediathequeConfig::class);
    }
}
