<?php

namespace Folklore\Mediatheque\Support;

use Folklore\Mediatheque\Contracts\UrlSigner;
use Folklore\Mediatheque\Enums\Visibility;
use Folklore\Mediatheque\Exceptions\InvalidConfig;
use Folklore\Mediatheque\Exceptions\InvalidPipeline;
use Folklore\Mediatheque\Ingest\Url\UrlPolicy;
use Folklore\Mediatheque\Pipelines\PipelineDefinition;
use Folklore\Mediatheque\Pipelines\Rendition;
use Folklore\Mediatheque\Transcoders\Ffmpeg\FfmpegTranscoder;
use Folklore\Mediatheque\Transcoders\Ffmpeg\Operation;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads `config('mediatheque')`, already merged with the package's defaults
 * (ConfigMerger), and validates each value as it reads it, so a mistake shows
 * with the key that is wrong.
 *
 * It reads the repository on every call: tests and applications can change
 * the config at runtime.
 */
final class MediathequeConfig
{
    /** Operation names: `app.bumper`, `video.transcode`. */
    private const string OPERATION_PATTERN = '/^[A-Za-z][A-Za-z0-9_-]*(\.[A-Za-z][A-Za-z0-9_-]*)*$/';

    public function __construct(
        private readonly Repository $config,
    ) {}

    /**
     * @internal
     */
    public function tablePrefix(): string
    {
        $prefix = $this->config->get('mediatheque.table_prefix', '');

        return is_string($prefix) ? $prefix : throw InvalidConfig::at('table_prefix', 'expected a string');
    }

    /**
     * The model class set in `models`: the package's model, or a model that
     * extends it ([decisions/0014](../../docs/decisions/0014-run-outcomes-and-model-contracts.md)).
     *
     * @template T of Model
     *
     * @param  class-string<T>  $base  The package's model
     * @return class-string<T>
     *
     * @internal
     */
    public function model(string $key, string $base): string
    {
        $class = $this->config->get('mediatheque.models.'.$key);

        if (! is_string($class) || ! is_a($class, $base, true)) {
            throw InvalidConfig::at('models.'.$key, sprintf('expected %s or a model that extends it', $base));
        }

        return $class;
    }

    /**
     * The prefix of media uids (`med`).
     *
     * @internal
     */
    public function mediaPrefix(): string
    {
        $prefix = $this->config->get('mediatheque.ids.media_prefix', 'med');

        return is_string($prefix) && preg_match('/^[a-z][a-z0-9]*$/', $prefix) === 1
            ? $prefix
            : throw InvalidConfig::at('ids.media_prefix', 'expected lowercase letters and digits, starting with a letter');
    }

    /**
     * The disk originals are stored on by default.
     *
     * @internal
     */
    public function defaultSource(): string
    {
        return $this->disk('source', $this->config->get('mediatheque.source'));
    }

    /**
     * Check that a value names a disk of `config('filesystems.disks')`.
     *
     * @internal
     */
    public function disk(string $key, mixed $name): string
    {
        if (! is_string($name) || $name === '') {
            throw InvalidConfig::at($key, 'expected the name of a disk of config/filesystems.php');
        }

        if (! is_array($this->config->get('filesystems.disks.'.$name))) {
            throw InvalidConfig::at($key, sprintf('"%s" is not a disk of config/filesystems.php; a source is a Laravel disk name', $name));
        }

        return $name;
    }

    /**
     * @internal
     */
    public function defaultVisibility(): Visibility
    {
        $visibility = $this->config->get('mediatheque.ingest.visibility', Visibility::Public->value);

        return is_string($visibility) && Visibility::tryFrom($visibility) !== null
            ? Visibility::from($visibility)
            : throw InvalidConfig::at('ingest.visibility', 'expected "public" or "private"');
    }

    /**
     * Whether ingest removes the location from images (`ingest.images.strip_location`).
     *
     * @internal
     */
    public function stripsLocation(): bool
    {
        $strip = $this->config->get('mediatheque.ingest.images.strip_location', true);

        return is_bool($strip) ? $strip : throw InvalidConfig::at('ingest.images.strip_location', 'expected true or false');
    }

    /**
     * The maximum size of an ingested file, in bytes: the type's, or the
     * default for every type. Null for no limit.
     */
    public function maxSize(?TypeDefinition $type = null): ?int
    {
        return $type->maxSize ?? self::size('ingest.max_size', $this->config->get('mediatheque.ingest.max_size'));
    }

    /**
     * The largest file ingest accepts of any type, in bytes: what a URL
     * import may download before its type is known. Null for no limit.
     *
     * @internal
     */
    public function largestMaxSize(): ?int
    {
        $largest = 0;

        foreach ([null, ...array_values($this->types())] as $type) {
            $max = $this->maxSize($type);
            if ($max === null) {
                return null;
            }
            $largest = max($largest, $max);
        }

        return $largest;
    }

    /**
     * What URL imports may download (`ingest.downloads`, docs/decisions/0032).
     *
     * @internal
     */
    public function urlPolicy(): UrlPolicy
    {
        $hosts = $this->config->get('mediatheque.ingest.downloads.hosts');
        if ($hosts !== null && (! is_array($hosts) || ! array_is_list($hosts) || array_filter($hosts, fn (mixed $host) => ! is_string($host) || $host === '') !== [])) {
            throw InvalidConfig::at('ingest.downloads.hosts', 'expected a list of host names, or null for any public host');
        }

        $allowHttp = $this->config->get('mediatheque.ingest.downloads.allow_http', false);
        if (! is_bool($allowHttp)) {
            throw InvalidConfig::at('ingest.downloads.allow_http', 'expected true or false');
        }

        $redirects = $this->config->get('mediatheque.ingest.downloads.redirects', 3);
        if (! is_int($redirects) || $redirects < 0) {
            throw InvalidConfig::at('ingest.downloads.redirects', 'expected 0 or a positive integer');
        }

        /** @var list<string>|null $hosts */
        return new UrlPolicy(
            hosts: $hosts,
            allowHttp: $allowHttp,
            redirects: $redirects,
            timeout: $this->positiveInt('ingest.downloads.timeout', 120),
            connectTimeout: $this->positiveInt('ingest.downloads.connect_timeout', 10),
            maxSize: self::size('ingest.downloads.max_size', $this->config->get('mediatheque.ingest.downloads.max_size', UrlPolicy::MAX_SIZE)),
        );
    }

    /**
     * The format of the paths of originals, and of the names of the files
     * the `ffmpeg` driver writes. It must contain `{media.uid}`, so each
     * media gets its own paths.
     *
     * @internal
     */
    public function filePathFormat(): string
    {
        $format = $this->config->get('mediatheque.file_path_format');

        if (! is_string($format) || ! str_contains($format, '{media.uid}') || ! str_contains($format, '{handle}') || ! str_contains($format, '{index}')) {
            throw InvalidConfig::at('file_path_format', 'expected a path format with {media.uid}, {handle} and {index}, such as "{type}/{media.uid}/{handle}{index}.{extension}"');
        }

        return $format;
    }

    /**
     * The format of the prefix of a run's files. It must contain `{run}`, so
     * a run never overwrites the files of another.
     *
     * @internal
     */
    public function runPathFormat(): string
    {
        $format = $this->config->get('mediatheque.run_path_format');

        if (! is_string($format) || ! str_contains($format, '{run}')) {
            throw InvalidConfig::at('run_path_format', 'expected a path format with {run}, such as "{type}/{media.uid}/{run}"');
        }

        return $format;
    }

    /**
     * The command of a binary: `ffmpeg`, `ffprobe`.
     */
    public function binary(string $name): string
    {
        $binary = $this->config->get('mediatheque.binaries.'.$name);

        return is_string($binary) && $binary !== '' ? $binary : throw InvalidConfig::at('binaries.'.$name, 'expected a command or an absolute path');
    }

    /**
     * Seconds the probe of one file can take.
     *
     * @internal
     */
    public function probeTimeout(): int
    {
        return $this->positiveInt('probe.timeout', 120);
    }

    /**
     * The embed providers whose pages can be ingested (docs/decisions/0029).
     *
     * @return list<string>
     *
     * @internal
     */
    public function embedProviders(): array
    {
        $providers = $this->config->get('mediatheque.embeds.providers', []);

        if (! is_array($providers) || ! array_is_list($providers) || array_filter($providers, fn (mixed $provider) => ! is_string($provider)) !== []) {
            throw InvalidConfig::at('embeds.providers', 'expected a list of provider names');
        }

        /** @var list<string> $providers */
        return $providers;
    }

    /**
     * The pipeline an embed runs once probed, or null for none.
     *
     * @internal
     */
    public function embedPipeline(): ?PipelineDefinition
    {
        $name = $this->optionalString('embeds.pipeline');

        return $name === null ? null : $this->pipeline($name);
    }

    /**
     * The pipeline that imports an embed's file, or null.
     *
     * @internal
     */
    public function embedImportPipeline(): ?PipelineDefinition
    {
        $name = $this->optionalString('embeds.import_pipeline');

        return $name === null ? null : $this->pipeline($name);
    }

    /**
     * Seconds the local prober waits for a provider's oEmbed.
     *
     * @internal
     */
    public function embedTimeout(): int
    {
        return $this->positiveInt('embeds.timeout', 5);
    }

    /**
     * The queue connection of the package's jobs; null for the default.
     *
     * @internal
     */
    public function jobsConnection(): ?string
    {
        return $this->optionalString('jobs.connection');
    }

    /**
     * The queue of the package's jobs; null for the connection's default.
     *
     * @internal
     */
    public function jobsQueue(): ?string
    {
        return $this->optionalString('jobs.queue');
    }

    /**
     * @internal
     */
    public function jobsTries(): int
    {
        return $this->positiveInt('jobs.tries', 3);
    }

    /**
     * Seconds a job, and each process it runs, can take.
     *
     * @internal
     */
    public function jobsTimeout(): int
    {
        return $this->positiveInt('jobs.timeout', 3600);
    }

    /**
     * The step of a rendition's progress at which RenditionProgressed is
     * dispatched: more than 0, at most 1.
     *
     * @internal
     */
    public function progressStep(): float
    {
        $step = $this->config->get('mediatheque.events.progress_step', 0.05);

        return (is_int($step) || is_float($step)) && $step > 0 && $step <= 1
            ? (float) $step
            : throw InvalidConfig::at('events.progress_step', 'expected a number more than 0 and at most 1');
    }

    /**
     * Seconds after which a run that is still running is stuck.
     *
     * @internal
     */
    public function monitoringStuckAfter(): int
    {
        return $this->positiveInt('monitoring.stuck_after', 3600);
    }

    /**
     * After how many days `mediatheque:prune` force-deletes a soft-deleted
     * media; null when it doesn't.
     *
     * @internal
     */
    public function pruneAfterDays(): ?int
    {
        return $this->optionalPositiveInt('prune.after_days', 30);
    }

    /**
     * After how many days `mediatheque:prune` deletes an ended run; null
     * when it doesn't.
     *
     * @internal
     */
    public function pruneRunsAfterDays(): ?int
    {
        return $this->optionalPositiveInt('prune.runs_after_days', 7);
    }

    /**
     * The most renditions the monitoring durations are computed over.
     *
     * @internal
     */
    public function monitoringMaxRows(): int
    {
        return $this->positiveInt('monitoring.max_rows', 10000);
    }

    /**
     * Seconds a temporary URL lives when url() returns one.
     */
    public function temporaryTtl(): int
    {
        $ttl = $this->config->get('mediatheque.urls.temporary_ttl', 3600);

        return is_int($ttl) && $ttl > 0 ? $ttl : throw InvalidConfig::at('urls.temporary_ttl', 'expected a number of seconds');
    }

    /**
     * The class of the `UrlSigner` set for a disk in `urls.signers` (#129),
     * or null when the disk signs its own URLs.
     *
     * @return class-string<UrlSigner>|null
     *
     * @internal
     */
    public function urlSigner(string $disk): ?string
    {
        return $this->urlSigners()[$disk] ?? null;
    }

    /**
     * @return array<string, class-string<UrlSigner>>
     */
    private function urlSigners(): array
    {
        $signers = $this->config->get('mediatheque.urls.signers', []);
        if ($signers === null) {
            return [];
        }

        if (! is_array($signers)) {
            throw InvalidConfig::at('urls.signers', 'expected an array of UrlSigner classes keyed by disk');
        }

        $classes = [];
        foreach ($signers as $disk => $class) {
            if (! is_string($disk) || ! is_string($class) || ! is_subclass_of($class, UrlSigner::class)) {
                throw InvalidConfig::at('urls.signers', 'expected an array of classes that implement '.UrlSigner::class.', keyed by disk');
            }
            $classes[$disk] = $class;
        }

        return $classes;
    }

    /**
     * The types, in the order of the config: detection picks the first that
     * accepts a mime.
     *
     * @return array<string, TypeDefinition>
     */
    public function types(): array
    {
        $types = [];

        foreach ($this->section('types') as $name => $definition) {
            if ($definition !== false) {
                $types[$name] = $this->readType($name, $definition);
            }
        }

        return $types;
    }

    public function type(string $name): TypeDefinition
    {
        return $this->types()[$name] ?? throw InvalidConfig::at('types', sprintf('the type "%s" is not configured', $name));
    }

    /**
     * The type of a mime sniffed from the content: the first type that
     * accepts it, or null.
     *
     * @internal
     */
    public function detectType(string $mime): ?TypeDefinition
    {
        foreach ($this->types() as $type) {
            if ($type->accepts($mime)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @return array<string, PipelineDefinition>
     *
     * @internal
     */
    public function pipelines(): array
    {
        $pipelines = [];

        foreach ($this->section('pipelines') as $name => $definition) {
            if ($definition !== false) {
                $pipelines[$name] = $this->readPipeline($name, $definition);
            }
        }

        return $pipelines;
    }

    /**
     * @internal
     */
    public function pipeline(string $name): PipelineDefinition
    {
        $definition = $this->section('pipelines')[$name] ?? false;

        if ($definition === false) {
            throw InvalidConfig::at('pipelines', sprintf('the pipeline "%s" is not configured', $name));
        }

        return $this->readPipeline($name, $definition);
    }

    /**
     * The application's operations of the ffmpeg transcoder
     * (`transcoders.ffmpeg.operations`, docs/decisions/0027): names like
     * `app.bumper`, which can't replace a built-in operation, and classes
     * that implement its Operation contract.
     *
     * @return array<string, class-string<Operation>>
     *
     * @internal
     */
    public function ffmpegOperations(): array
    {
        $key = 'transcoders.ffmpeg.operations';
        $operations = $this->config->get('mediatheque.'.$key) ?? [];

        if (! is_array($operations)) {
            throw InvalidConfig::at($key, 'expected an array of operation classes keyed by operation name');
        }

        $read = [];
        foreach ($operations as $name => $class) {
            if (! is_string($name) || preg_match(self::OPERATION_PATTERN, $name) !== 1) {
                throw InvalidConfig::at($key, sprintf(
                    '"%s" is not an operation name: segments of letters, digits, "_" and "-", separated by dots, such as "app.bumper"',
                    is_string($name) ? $name : get_debug_type($name),
                ));
            }
            if (isset(FfmpegTranscoder::OPERATIONS[$name])) {
                throw InvalidConfig::at($key.'.'.$name, 'a built-in operation can\'t be replaced: give yours another name, such as "app.'.$name.'"');
            }
            if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Operation::class)) {
                throw InvalidConfig::at($key.'.'.$name, sprintf(
                    'expected a class that implements %s, got "%s"',
                    Operation::class,
                    is_string($class) ? $class : get_debug_type($class),
                ));
            }
            $read[$name] = $class;
        }

        return $read;
    }

    /**
     * The pipeline a type runs by default, or null when it has none.
     *
     * @internal
     */
    public function pipelineOfType(string $type): ?PipelineDefinition
    {
        $pipeline = $this->type($type)->pipeline;

        return $pipeline !== null ? $this->pipeline($pipeline) : null;
    }

    /**
     * The name of the rendition a media of this type is played from, or null
     * when its pipeline has none.
     */
    public function mainRenditionOfType(string $type): ?string
    {
        $types = $this->types();

        if (! isset($types[$type]) || $types[$type]->pipeline === null) {
            return null;
        }

        return $this->pipeline($types[$type]->pipeline)->mainRendition()?->name;
    }

    /**
     * Read every type and pipeline, so a mistake throws now.
     *
     * @internal
     */
    public function validate(): void
    {
        $this->tablePrefix();
        $this->mediaPrefix();
        $this->defaultSource();
        $this->defaultVisibility();
        $this->stripsLocation();
        $this->filePathFormat();
        $this->runPathFormat();
        $this->maxSize();
        $this->temporaryTtl();
        $this->urlSigners();
        $this->binary('ffmpeg');
        $this->binary('ffprobe');
        $this->ffmpegOperations();
        $this->probeTimeout();
        $this->jobsConnection();
        $this->jobsQueue();
        $this->jobsTries();
        $this->jobsTimeout();
        $this->progressStep();
        $this->pruneAfterDays();
        $this->pruneRunsAfterDays();
        $this->monitoringStuckAfter();
        $this->monitoringMaxRows();
        $this->types();
        $this->pipelines();
    }

    /**
     * @return array<string, mixed>
     */
    private function section(string $key): array
    {
        $section = $this->config->get('mediatheque.'.$key, []);

        if (! is_array($section)) {
            throw InvalidConfig::at($key, 'expected an array keyed by name');
        }

        $keyed = [];
        foreach ($section as $name => $value) {
            if (! is_string($name)) {
                throw InvalidConfig::at($key, 'expected an array keyed by name');
            }
            $keyed[$name] = $value;
        }

        return $keyed;
    }

    private function readType(string $name, mixed $definition): TypeDefinition
    {
        $key = 'types.'.$name;

        if (! is_array($definition)) {
            throw InvalidConfig::at($key, 'expected an array, or false to remove the type');
        }

        if (! Rendition::isValidHandle($name)) {
            throw InvalidConfig::at($key, 'a type name starts with a letter, then letters, digits, "_" and "-"');
        }

        $mimes = $definition['mimes'] ?? null;
        if (! is_array($mimes) || $mimes === [] || ! array_is_list($mimes)) {
            throw InvalidConfig::at($key.'.mimes', 'expected a list of mime patterns, such as "video/*"');
        }
        foreach ($mimes as $mime) {
            if (! is_string($mime) || preg_match('#^[a-z0-9*][a-z0-9.+*-]*/[a-z0-9*][a-z0-9.+*-]*$#', strtolower($mime)) !== 1) {
                throw InvalidConfig::at($key.'.mimes', sprintf('"%s" is not a mime pattern, such as "video/*"', is_string($mime) ? $mime : get_debug_type($mime)));
            }
        }

        $pipelines = $this->section('pipelines');
        if (array_key_exists('pipeline', $definition)) {
            $pipeline = $definition['pipeline'];
            if ($pipeline !== null && (! is_string($pipeline) || ($pipelines[$pipeline] ?? false) === false)) {
                throw InvalidConfig::at($key.'.pipeline', sprintf(
                    'expected the name of a configured pipeline, or null for none; "%s" is not configured',
                    is_string($pipeline) ? $pipeline : get_debug_type($pipeline),
                ));
            }
        } else {
            $pipeline = ($pipelines[$name] ?? false) !== false ? $name : null;
        }

        return new TypeDefinition(
            name: $name,
            mimes: array_map(fn (string $mime) => strtolower($mime), $mimes),
            pipeline: $pipeline,
            maxSize: self::size($key.'.max_size', $definition['max_size'] ?? null),
        );
    }

    private function readPipeline(string $name, mixed $definition): PipelineDefinition
    {
        $key = 'pipelines.'.$name;

        if (! is_array($definition)) {
            throw InvalidConfig::at($key, 'expected an array, or false to remove the pipeline');
        }

        if ($name === PipelineDefinition::PROBE) {
            throw InvalidConfig::at($key, 'the pipeline name "probe" is reserved for pending probes');
        }

        try {
            $pipeline = PipelineDefinition::fromArray($name, $definition);
        } catch (InvalidPipeline $exception) {
            throw InvalidConfig::at($key, $exception->getMessage());
        }

        if ($pipeline->source !== null) {
            $this->disk($key.'.source', $pipeline->source);
        }

        return $pipeline;
    }

    private function positiveInt(string $key, int $default): int
    {
        $value = $this->config->get('mediatheque.'.$key, $default);

        return is_int($value) && $value > 0 ? $value : throw InvalidConfig::at($key, 'expected a positive integer');
    }

    private function optionalPositiveInt(string $key, int $default): ?int
    {
        $value = $this->config->get('mediatheque.'.$key, $default);

        return $value === null || (is_int($value) && $value > 0) ? $value : throw InvalidConfig::at($key, 'expected a positive integer, or null');
    }

    private function optionalString(string $key): ?string
    {
        $value = $this->config->get('mediatheque.'.$key);

        return $value === null || $value === '' ? null : (is_string($value) ? $value : throw InvalidConfig::at($key, 'expected a name, or null for the default'));
    }

    /**
     * A size in bytes, from an integer or a string with a unit: `500M`,
     * `2G`.
     */
    private static function size(string $key, mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\s*(\d+)\s*([KMGT]?)B?\s*$/i', $value, $matches) === 1) {
            $exponent = match (strtoupper($matches[2])) {
                'K' => 1,
                'M' => 2,
                'G' => 3,
                'T' => 4,
                default => 0,
            };
            $size = (int) $matches[1] * 1024 ** $exponent;

            if ($size > 0) {
                return $size;
            }
        }

        throw InvalidConfig::at($key, 'expected a size in bytes, or a string such as "500M" or "2G"');
    }
}
