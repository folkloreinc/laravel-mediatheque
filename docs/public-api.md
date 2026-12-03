# Public API of 2.0

Once 2.0 is tagged, semver covers the public API below: a break of it waits for 3.0. Everything else in `src/` is marked `@internal` and may change in any release ([#181](https://github.com/folkloreinc/laravel-mediatheque/issues/181)).

There is one level. A class or a member is public when the docs or a stub tell an application to use it, or when a package or an application built on this one uses it outside its tests. Otherwise it is `@internal`. Making something public later is additive, so when in doubt it is internal.

## What is public

| Namespace | Public |
|---|---|
| Root | `ServiceProvider` |
| `Facades\` | `Mediatheque`, and `Mediatheque::fake()` |
| `Contracts\` | Every contract: `Mediatheque`, `Ingestor`, `Prober`, `Recorder`, `Transcoder`, `UrlGenerator`, `UrlSigner`, `Models\Media`, `Models\File`, `Models\PipelineRun`, `Models\PipelineJob`, and the 1.x `Type\Factory` and `Type\Type` (deprecated, until 3.0) |
| `Models\` | `Media`, `File`, `PipelineRun`, `PipelineJob`: applications extend them, so their relations (`mediaFiles()`, `pipelineRuns()`, `pipelineJobs()`…) and protected members are public |
| `Concerns\` | `HasMedias`; `Support\Traits\HasMedias` is its 1.x name (deprecated, until 3.0) |
| `Enums\`, `Events\`, `Exceptions\` | Every class, and `Ingest\Url\UrlUnreadable`. The public properties of the events are public |
| `Ingest\` | `Source`, `SourceKind`, `IngestOptions` |
| `Pipelines\` | `Rendition`, `RenditionCondition`, `Outputs`, `OutputFile`, `Processing`, and the constant `PipelineDefinition::PROBE` |
| `Probe\` | `ProbeOutcome` |
| `Transcoders\` | `TranscoderManager`, `Capabilities`, `TranscoderError` |
| `Transcoders\Ffmpeg\` | What a custom operation implements, receives, returns and throws: `Operation`, `OperationContext`, `LocalOutput`, `OperationFailed`, `ChecksRequirements`, `ReadsNoFile`, and `Ffmpeg` to run ffmpeg |
| `Monitoring\` | `Monitoring` and the value objects it takes and returns |
| `Support\` | `Models`, `Migrations`, `Uid`, `MediaUsage`, `TypeDefinition`, and six methods of `MediathequeConfig`: `types()`, `type()`, `maxSize()`, `binary()`, `temporaryTtl()` and `mainRenditionOfType()` |
| `References\`, `Metadata\` | `MediaReference`, `MetadataKey` |
| `Http\Resources\` | `MediaResource` and `FileResource`: applications extend them |
| `Testing\` | `MediathequeFake`, `FakeTranscoder`, and the models of `Testing\Models\` |
| `Compat\` | `MetadataValue` and `MediaBuilder` (deprecated, until 3.0), and the 1.x methods of the models listed in [upgrade.md](upgrade.md) |

A public class can have `@internal` members: the methods of `Models\PipelineRun` that are not on its contract, the named constructors of the exceptions, the constructors of the fakes, every member of `PipelineDefinition` other than `PROBE`, and the other methods of `MediathequeConfig`.

These names are public too, without a class:

- the artisan commands and their options, and the config keys;
- the names of the operations (`video.transcode`), of the pipelines and of the `media` resolver of `laravel-image`;
- `Route::mediathequeDashboard()` and the gates `viewMediathequeDashboard` and `operateMediathequeDashboard`;
- `rector.php`;
- the published tables and their columns, `medias_pivot` included: the application owns its migrations, and a change to the schema comes with a migration.

## What is internal

Every class marked `@internal`: the implementations behind the contracts (`MediathequeManager`, `MediaIngestor`, `EloquentRecorder`, `PipelineRunner`, `LocalProber`, `DiskUrlGenerator`, `FfmpegTranscoder` and its built-in operations…), the queued jobs, the commands, the dashboard, the upgrade and its Rector rules, the 1.x compatibility layer, and the doubles `Mediatheque::fake()` returns typed as their contracts. Reach them through the facade, the contracts and the names above.

## Limits

What the package supports where its contracts are narrower than its code:

- **Models.** A configured model (`models.*`) must be the package's or extend it, which the provider checks when the application boots. The model contracts are for reading and for the fake: package code also relies on the relations, the columns and the internal methods of its own models, and the contracts don't declare them.
- **Ingest.** The `Ingestor` contract has only `ingest()`. `Mediatheque::replaceOriginal()` doesn't go through an application's own `Ingestor`.
- **Probe.** The `ffmpeg` driver probes the files it writes with the package's local prober, on the worker, and not with the bound `Prober`, which can be remote. The bound `Prober` probes originals.
- **Jobs.** The queued jobs are internal. Tests go through `Mediatheque::fake()` or the facade (`ingest()`, `runPipeline()`, `probeAgain()`) rather than constructing or faking a job by class.
- **Usages.** `HasMedias` has five public methods (`medias()`, `media()`, `attachMedia()`, `syncMedias()`, `detachMedia()`). Code that needs more reads the `medias` relation and its pivot, whose columns are public as the rest of the schema is.

## Who uses what

The public list comes from the docs and from what the packages and applications built on this one use outside their tests:

- `laravel-folklore` 2 extends `Models\Media`, `Models\File` and `MediaResource`, uses `HasMedias`, `Support\Models`, `MediaReference` and `Uid`, and reads the `handle` column of the pivot.
- Panneau 5 uses the `Mediatheque` contract, `Source`, the model contracts, enums and exceptions, `Support\Models`, `TypeDefinition`, `MediathequeConfig` (`types()`, `type()`, `maxSize()`) and `Testing\Models\FakeMedia`.
- `laravel-eclair` implements `Transcoder` and `Prober`, reports to `Recorder`, registers with `TranscoderManager::extend()`, and uses `Rendition`, `Outputs`, `OutputFile`, `ProbeOutcome`, `Capabilities`, `TranscoderError`, `MetadataKey`, `Support\Models` and `PipelineDefinition::PROBE`.
- `laravel-image` 2 listens to `MediaVisibilityChanged` and `OriginalReplaced`.
- Applications use the facade, `HasMedias`, the events, enums and exceptions, `Source`, `MediaUsage`, and `MediathequeConfig` (`temporaryTtl()`, `mainRenditionOfType()`).
