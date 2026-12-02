# Public API of 2.0

- Status: **proposal**, for review in [#181](https://github.com/folkloreinc/laravel-mediatheque/issues/181). Nothing in `src/` changes until it is accepted.
- References: `v2.x` at `104a8d4` (after #192, #193, #196, #197, #198). Line numbers are those of that commit.

Once 2.0 is tagged, semver covers the public API: a break of it waits for 3.0. Today nothing says what that API is. 9 classes of the 210 files of `src/` are marked `@internal` (and 2 methods), so every other class, including the Eloquent recorder, the pipeline runner and the config reader, would be frozen by the tag.

## The rule

A class is **public** when it is one of:

- a contract (`Contracts\`), the facade, `MediathequeFake` and the fakes its methods return;
- a value a public method takes or returns: `Source`, `IngestOptions`, `Rendition`, `Outputs`, `ProbeOutcome`, `TranscoderError`, the monitoring value objects…;
- an enum, an event, an exception;
- a model (public **for extension**: applications subclass it);
- an extension point documented in [architecture.md](architecture.md#extension): `TranscoderManager::extend()`, the `ffmpeg` driver's `Operation` and what it receives, `HasMedias`, the JSON resources;
- a class a known consumer uses outside its tests (`laravel-folklore`, Panneau 5, `laravel-eclair`, `laravel-image`; see [Consumers](#consumers)).

Everything else is `@internal`: it may change in any release. A public class can have `@internal` methods, listed below; a method stays public only if one of the criteria above needs it.

Three kinds of names are public without their class being so: artisan commands and their options, config keys, and the names of operations (`video.transcode`), pipelines and resolvers (`media`). Queued jobs are a special case: their class name and serialized properties must survive a deploy while jobs are in the queue, and tests fake them by name (`Bus::fake([ProbeMedia::class])`), so the class name is public and the rest is internal.

Statuses below: **Public**, **Extension** (public for extension: subclassing is supported, and protected members are API), **Internal**. "already" marks what is `@internal` today.

## Classes

210 files: **104 Public** (5 of them by name only, the jobs), **7 Extension**, **99 Internal** (9 already marked; 2 more methods are marked in classes that become internal anyway).

### `Contracts/` (13)

| Class | Status | Reason |
|---|---|---|
| `Mediatheque` | Public | Entry point behind the facade. Missing `monitoringScope()` ([below](#monitoringscope-off-the-contract)) |
| `Ingestor` | Public | Bound in the container; documented to be replaced |
| `Prober` | Public | Bound; `laravel-eclair` decorates it |
| `Recorder` | Public | Drivers report through it (`laravel-eclair`) |
| `Transcoder` | Public | Implemented by drivers (`laravel-eclair`) |
| `UrlGenerator` | Public | Bound; documented to be replaced |
| `UrlSigner` | Public | Planned extension point (#129) |
| `Models/Media`, `Models/File`, `Models/PipelineRun`, `Models/PipelineJob` | Public | Every event and public method speaks them. `PipelineRun` lacks what the package reads ([below](#pipelinerun-methods-off-the-contract)) |
| `Type/Factory`, `Type/Type` | Public, deprecated | 1.x API kept until 3.0 ([upgrade.md](upgrade.md)) |

### `Facades/` (1)

| Class | Status | Reason |
|---|---|---|
| `Mediatheque` | Public | The documented API, and `fake()` |

### Root (2)

| Class | Status | Reason |
|---|---|---|
| `ServiceProvider` | Public (name only) | Registered by applications and test cases (`laravel-folklore`, `laravel-eclair`, Panneau tests). `register()` and `boot()` are Laravel's |
| `MediathequeManager` | Internal | Reached through `Contracts\Mediatheque`; nothing names it |

### `Models/` (4)

| Class | Status | Reason |
|---|---|---|
| `Media` | Extension | `models.media`; `laravel-folklore` extends it. Relations `mediaFiles()`, `pipelineRuns()`, `derivedFrom()` and `replaceOriginal()`, `setVisibility()`, `delete()` are public |
| `File` | Extension | `models.file`; `laravel-folklore` extends it. Relations `media()`, `pipelineJob()` |
| `PipelineRun` | Extension | `models.pipeline_run`. Relations `pipelinable()`, `pipelineJobs()`. **Internal:** `snapshot()`, `UID_PREFIX`, `hasJobWithStatus()`; `runOptions()`, `isRefresh()`, `embedImport()`, `mainRendition()`, `nextPipeline()`, `allJobsEnded()` depending on Q1 |
| `PipelineJob` | Extension | `models.pipeline_job`. Relation `pipelineRun()` |

### `Enums/` (9)

All **Public**: `ImportMode`, `JobStatus`, `MediaStatus`, `PipelineStatus`, `ProbeKind`, `ProgressReporting`, `RejectionReason`, `TranscoderErrorCode`, `Visibility`. Contract methods and events return them. (`ImportMode` is missing from the list in [architecture.md](architecture.md#package-layout).)

### `Events/` (21)

All **Public**: `EmbedRefreshed`, `EmbedUnavailable`, `IngestRejected`, `MediaCreated`, `MediaDeleted`, `MediaFailed`, `MediaProbed`, `MediaReady`, `MediaRestored`, `MediaUpdated`, `MediaVisibilityChanged`, `OriginalReplaced`, `PipelineCanceled`, `PipelineCompleted`, `PipelineFailed`, `PipelineStarted`, `RenditionCanceled`, `RenditionCompleted`, `RenditionFailed`, `RenditionProgressed`, `RenditionSkipped`. Their public properties are API (`laravel-image` reads `$event->media`).

### `Exceptions/` (9)

All **Public**: `MediathequeException`, `FileRejected`, `InvalidConfig`, `InvalidPath`, `InvalidPipeline`, `InvalidReference`, `InvalidTransform`, `InvalidUid`, `MediaInUse` (Panneau catches `FileRejected`, `MediaInUse` and `InvalidConfig`). **Internal:** the named constructors `InvalidConfig::at()`, `InvalidUid::prefix()`, `InvalidReference::for()`, `MediaInUse::for()`, `FileRejected::because()`.

### `Ingest/` (12)

| Class | Status | Reason |
|---|---|---|
| `Source` | Public | Argument of `ingest()`, `replaceOriginal()`, the `Ingestor` contract; Panneau builds them |
| `SourceKind` | Public | Type of `Source::$kind` |
| `IngestOptions` | Public | Argument of the contracts |
| `MediaIngestor` | Internal | The bound `Ingestor` |
| `OriginalReplacer` | Internal | Behind `Mediatheque::replaceOriginal()`; goes around `Ingestor` ([below](#originalreplacer-and-mediaingestor)) |
| `PathFormatter` | Internal | Configured through `file_path_format` and `run_path_format`, not called by applications |
| `ContentType`, `GpsStripper`, `SvgSanitizer`, `IncomingFile` | Internal | Steps of ingest |
| `TransactionFiles` | Internal | Rollback cleanup (#182) |
| `BinaryFile` | Internal (already) | Helper of `GpsStripper` |

### `Ingest/Url/` (9)

| Class | Status | Reason |
|---|---|---|
| `UrlUnreadable` | Public | Thrown by ingest (a `FileRejected` with `$status`) |
| `UrlGuard`, `UrlPolicy`, `UrlDownloader`, `HostResolver`, `PublicAddress` | Internal | The SSRF guard of URL imports ([0032](decisions/0032-url-imports-and-the-ssrf-guard.md)); configured through `ingest.urls` |
| `LimitedSink`, `PinnedConnection`, `Target` | Internal (already) | |

`UrlDownloader`'s second `@internal` method (`UrlDownloader.php:154`) becomes redundant.

### `Pipelines/` (12)

| Class | Status | Reason |
|---|---|---|
| `Rendition` | Public | `PipelineJob::rendition()`, `OperationContext::$rendition`; drivers read `name`, `operation`, `options` (`laravel-eclair`). **Internal:** `fromArray()`, `withOptions()`, `definitionHash()` |
| `RenditionCondition` | Public | Type of `Rendition::$when`. **Internal:** `matches()`, `isEmpty()` |
| `PipelineDefinition` | Public | Returned by the public part of `MediathequeConfig` (Q3); `laravel-eclair` reads `PROBE`. Public: `PROBE`, `$name`, `$transcoder`, `$source`, `$renditions`, `rendition()`, `mainRendition()`, `toArray()`. **Internal:** `fromArray()`, `withOptions()`, `closeUnderFrom()`, `dependentsOf()`, `appliesTo()` |
| `Outputs`, `OutputFile` | Public | Arguments of `Recorder::completed()`; `laravel-eclair` builds them |
| `Processing` | Public | Returned by `Media::processing()` |
| `PipelineRunner` | Internal | Behind `runPipeline()` (Q2) |
| `EloquentRecorder` | Internal | The bound `Recorder` (Q2) |
| `RunActions` | Internal | Behind `retry()`, `cancel()`, `refresh()`, `probeAgain()` |
| `Progress`, `Span` | Internal | Computations of the run's progress and of `start`/`duration` |
| `RunFailure` | Internal (already) | |

### `Probe/` (7)

| Class | Status | Reason |
|---|---|---|
| `ProbeOutcome` | Public | Returned by `Prober::probe()`; `laravel-eclair` builds it |
| `LocalProber`, `OEmbedProber` | Internal | The bound `Prober` and its embed half (Q2) |
| `ProbeResults`, `ImagePlaceholder`, `ThumbHash` | Internal | |
| `ProviderError` | Internal (already) | |

### `Transcoders/` (3) and `Transcoders/Ffmpeg/` (9 + 9 operations)

| Class | Status | Reason |
|---|---|---|
| `TranscoderManager` | Public | `extend()` is the documented way to register a driver (`laravel-eclair`); `driver()` |
| `Capabilities` | Public | `Transcoder::capabilities()` |
| `TranscoderError` | Public | Contract methods, events, `OperationFailed` |
| `Ffmpeg/Operation`, `Ffmpeg/OperationContext`, `Ffmpeg/LocalOutput`, `Ffmpeg/OperationFailed`, `Ffmpeg/ChecksRequirements`, `Ffmpeg/ReadsNoFile` | Public | What a custom operation implements, receives, returns and throws ([0027](decisions/0027-custom-operations-and-run-options.md)) |
| `Ffmpeg/Ffmpeg` | Public | [upgrade.md](upgrade.md#custom-pipeline-jobs) tells custom operations to run ffmpeg with it |
| `Ffmpeg/FfmpegTranscoder` | Internal | Reached as the `ffmpeg` driver. `OPERATIONS` is named in 0027: the list of built-in names is documentation, not a constant to read (Q2) |
| `Ffmpeg/VideoSource` | Internal (already) | |
| `Ffmpeg/Operations/*` (`AudioTranscode`, `AudioWaveform`, `DocumentThumbnails`, `EmbedThumbnail`, `ImageConvert`, `VideoFrames`, `VideoPoster`, `VideoThumbnails`, `VideoTranscode`) | Internal | Reached by operation name; a built-in name can't be replaced (0027) |

### `Jobs/` (5)

| Class | Status | Reason |
|---|---|---|
| `ProbeMedia`, `RunRendition`, `ApplyVisibility`, `DeleteStoredFiles`, `DeleteRunFiles` | Public (name only) | Serialized in the queue across deploys; faked by name in consumers' tests. **Internal:** constructors and `handle()` |

### `Monitoring/` (8)

| Class | Status | Reason |
|---|---|---|
| `Monitoring` | Public | Documented as the read model "an application's own views read" ([architecture.md](architecture.md#monitoring)). **Internal:** `scopeUsing()` (use `Mediatheque::monitoringScope()`) |
| `Overview`, `Page`, `Period`, `RunFilters`, `FailureGroup`, `RenditionDurations`, `Throughput` | Public | Its arguments and results |

### `Support/` (10)

| Class | Status | Reason |
|---|---|---|
| `Models` | Public | The configured model classes; used by `laravel-folklore` (also in code its installer writes), Panneau and `laravel-eclair`. **Internal:** `table()` |
| `Uid` | Public | `laravel-folklore` validates uids with `isValid()` |
| `MediaUsage` | Public | `Media::usages()` |
| `TypeDefinition` | Public | Returned by the config's types; Panneau reads it |
| `MediathequeConfig` | Public, subset (Q3) | Panneau reads `types()`, `type()`, `maxSize()`; 0027 tells custom operations to use `binary()`. Proposed public: those four, `pipelines()`, `pipeline()`. **Internal:** the other ~30 methods |
| `Traits/HasMedias` | Public, deprecated | 1.x name, alias until 3.0 |
| `Binaries`, `ConfigMerger`, `LocalCopy`, `LocalFiles` | Internal | |

### `Concerns/` (1)

| Class | Status | Reason |
|---|---|---|
| `HasMedias` | Public | The usage graph's API; `laravel-folklore`'s models use `medias()` and `syncMedias()`. **Internal:** `mediaPivotRows()` (protected) |

### `References/` (1), `Metadata/` (1)

| Class | Status | Reason |
|---|---|---|
| `MediaReference` | Public | `resolve()` takes it; `laravel-folklore` parses with it |
| `MetadataKey` | Public | The canonical keys; `laravel-eclair` maps to them |

### `Http/Resources/` (5)

| Class | Status | Reason |
|---|---|---|
| `MediaResource` | Extension | The JSON shape of [0010](decisions/0010-json-resource.md); `laravel-folklore` extends it. `thumbnailUrl()` and `files()` (protected) are API |
| `FileResource` | Extension | Built by `MediaResource::files()`. **Internal:** `url()` (static) |
| `PipelineRunResource`, `PipelineJobResource` | Internal | The dashboard's endpoints, "not a versioned API" |
| `FormatsTimes` | Internal | |

### `Testing/` (10)

| Class | Status | Reason |
|---|---|---|
| `MediathequeFake` | Public | Returned by `Mediatheque::fake()`. **Internal:** `ingestSource()`, `createRun()` |
| `Models/FakeMedia`, `Models/FakeFile`, `Models/FakePipelineRun`, `Models/FakePipelineJob` | Public | Their state is public for tests; Panneau checks `instanceof FakeMedia` outside its tests. **Internal:** constructors |
| `FakeTranscoder` | Public | Returned by `MediathequeFake::transcoder()`. **Internal:** constructor |
| `FakeIngestor`, `FakeProber`, `FakeUrlGenerator`, `InMemoryRecorder` | Internal | Returned typed as their contracts |

### `Compat/` (11)

| Class | Status | Reason |
|---|---|---|
| `MetadataValue` | Public, deprecated | Returned by the 1.x `getMetadata()` |
| `MediaBuilder` | Extension, deprecated | The builder of `Models\Media`: an application model with its own builder extends it to keep `with('files')` |
| `Concerns/HasV1MediaMethods`, `Concerns/HasV1FileMethods` | Internal | Their methods are public through the models until 3.0, not the trait names |
| `LegacyType`, `LegacyTypes` | Internal | Implementations of the deprecated `Type` contracts |
| `LegacyBindings`, `LegacyConfig`, `ConfigConversion`, `V1Defaults`, `Deprecation` | Internal | |

### `Console/` (5), `Dashboard/` (6), `Upgrade/` (13), `Rector/` (4)

All **Internal**: the public parts are the command names and options, `Route::mediathequeDashboard()`, the gates `viewMediathequeDashboard` and `operateMediathequeDashboard`, and `rector.php`.

- `Console/`: `InstallCommand`, `PruneCommand`, `RefreshEmbedsCommand`, `StatusCommand`, `UpgradeCommand`. Exception: `InstallCommand::migrations()` is used by `laravel-folklore`'s and `laravel-eclair`'s test cases (Q6).
- `Dashboard/`: `Authorize`, `Gates`, `Problem`, `Routes`, `Controllers/ApiController`, `Controllers/PageController`.
- `Upgrade/`: `Converter`, `Inspector`, `JsonDataColumns`, `LegacyConfigFile` (one method already `@internal`, line 82), `LegacyHandle`, `LegacyJobs`, `LegacyMetadata`, `LegacyPipelineDefinition`, `LegacyTables`, `ReferenceCount`, `ReferenceRewriter`, `Report`, `Row`.
- `Rector/`: `GetFileRector`, `MetadataValueRector`, `RenameV1MethodsRector`, `RunPipelineRector`.

### `Casts/` (2), `Embeds/` (4), `Images/` (1), `Urls/` (3)

| Class | Status | Reason |
|---|---|---|
| `Casts/Json`, `Casts/MediaTransform` | Internal | Casts of the package's models |
| `Embeds/EmbedMatch`, `Embeds/EmbedProviders` | Internal | Recognition of embed pages, behind `Source::embed()` |
| `Embeds/EmbedRefreshes`, `Embeds/ImportedOriginal` | Internal (already) | |
| `Images/MediaResolver` | Internal | `laravel-image` reaches it through its own `SourceResolver` contract and the `media` name |
| `Urls/DiskUrlGenerator` | Internal | The bound `UrlGenerator` |
| `Urls/VisibilityChanger` | Internal | Behind `setVisibility()` |
| `Urls/Download` | Internal | |

## Where the package goes around its contracts

`Support\Models` says "Package code creates and queries models through these, never through the package's own classes." The places below don't.

### `PipelineRun` methods off the contract

`Models\PipelineRun` has methods `Contracts\Models\PipelineRun` lacks (`src/Models/PipelineRun.php:145`, `215-259`, `326-337`): `snapshot()` (static), `runOptions()`, `isRefresh()`, `embedImport()`, `mainRendition()`, `nextPipeline()`, `allJobsEnded()`, `hasJobWithStatus()`, and the constant `UID_PREFIX` (59). Package code checks `instanceof Folklore\Mediatheque\Models\PipelineRun` to reach them. Only two places throw "must extend"; the others skip silently, so a `models.pipeline_run` that implements the contract without extending the model half works.

| Place | What it does | If the model doesn't extend `Models\PipelineRun` | Fix |
|---|---|---|---|
| `src/Jobs/ProbeMedia.php:183` | Finds the open probe run | Never finds it, so it goes on to create one, which throws (next row) | Query through `Models::pipelineRun()`, typed `Model&PipelineRunContract` |
| `src/Jobs/ProbeMedia.php:189`, `192-193`, `202` | Creates the probe run: `UID_PREFIX`, `snapshot()` | Throws "must extend" | Move `snapshot()` and the prefix out of the model (an internal `RunSnapshot`, `Uid::RUN`) |
| `src/Pipelines/PipelineRunner.php:100`, `103-104`, `114` | Creates runs: `UID_PREFIX`, `snapshot()` | Throws "must extend" | Same |
| `src/Pipelines/EloquentRecorder.php:182` | Loads the job's run under lock | Throws "The run of the pipeline job is gone": every report fails with a misleading message | Contract type |
| `src/Pipelines/EloquentRecorder.php:122`, `238`, `259` | `isRefresh()` on probe runs | (unreachable after 182) | Contract method, or read from the snapshot (Q1) |
| `src/Pipelines/EloquentRecorder.php:125` | `nextPipeline()` after a probe | (idem) | Idem |
| `src/Pipelines/EloquentRecorder.php:425`, `432-433` | `allJobsEnded()`, `hasJobWithStatus()` | (idem) | Compute from `jobs()`, which the contract has |
| `src/Pipelines/EloquentRecorder.php:467` | `mainRendition()` decides the media's status | (idem) | Contract method, or snapshot (Q1) |
| `src/Pipelines/RunActions.php:192-196` (`fresh()`) | Reloads the run for `retry()`, `cancel()`, `refresh()` (49, 108, 138) | Returns null: the three actions do nothing and return null/false | Contract type |
| `src/Pipelines/RunActions.php:74`, `77` | `runOptions()`, `embedImport()` on retry | (unreachable) | Contract method, or snapshot (Q1) |
| `src/Pipelines/RunActions.php:184` | `nextPipeline()` of the last probe, for `probeAgain()` | The media is probed again without the pipeline ingest chose | Idem |
| `src/Jobs/RunRendition.php:159` | Loads the run of an `ffmpeg` job | Returns early: **the rendition stays `queued` for ever** | Contract type |
| `src/Ingest/OriginalReplacer.php:281` | Cancels the runs in progress on replacement | Skips them: old runs keep running and record over the new original | Contract type |
| `src/Ingest/OriginalReplacer.php:367` | `nextPipeline()` of the last probe | The new original loses the chosen pipeline | Contract method, or snapshot (Q1) |
| `src/Embeds/ImportedOriginal.php:32` | `embedImport()` on `PipelineCompleted` | The embed's original is never replaced (`ImportMode::ReplaceOriginal`) | Idem |
| `src/Upgrade/Converter.php:292` | `UID_PREFIX` | — (constant only) | `Uid::RUN` |

`MediathequeConfig::model()` (`src/Support/MediathequeConfig.php:53`) accepts any Eloquent model that implements the contract, and only `mediatheque:install` calls `validate()` (`src/Console/InstallCommand.php:58`), which doesn't read `models`. Nothing checks at boot.

### Eloquent relations and columns

Even with option (b), package code relies on the package models' relation names and columns, which no contract declares ([0014](decisions/0014-run-outcomes-and-model-contracts.md) allows it "inside the Eloquent implementations"):

- `pipelineJobs`: `EloquentRecorder.php:179,186,277,436`, `PipelineRunner.php:132`, `RunActions.php:91,194`, `ProbeMedia.php:179,212`, `RunRendition.php:157`, `OriginalReplacer.php:273,285`;
- `mediaFiles`: `MediathequeManager.php:87,105,110`, `MediaIngestor.php:393,464`, `OriginalReplacer.php:212,252`, `EloquentRecorder.php:414,475`, `ApplyVisibility.php:47`, `MediaResolver.php:90`, `RefreshEmbedsCommand.php:81`;
- `pipelineRuns`: `RefreshEmbedsCommand.php:88`; `pipelinable`: `PipelineRunner.php:131`, `ProbeMedia.php:211`;
- `pipelinable`, `media`, `pipelineRun` in `whereHas`: `Monitoring.php:279,320,334`;
- columns (`uid`, `definition`, `definition_hash`, `pipelinable_*`, `status`…) in every `forceFill()` and `where()`.

So a configured model is a subclass of the package's model in practice, whatever the contracts say. This weighs for option (a).

### `Model` checks

Package code also checks `instanceof Illuminate\Database\Eloquent\Model`. `Models` already requires an Eloquent model, so these narrow a contract to `Model&Contract`; most only matter for the fake's models. Listed so the decision covers them:

| Place | On failure |
|---|---|
| `src/Ingest/OriginalReplacer.php:74`, `src/Urls/VisibilityChanger.php:36`, `src/Pipelines/PipelineRunner.php:80`, `src/Ingest/PathFormatter.php:140`, `src/Pipelines/EloquentRecorder.php:168`, `491` | Throws |
| `src/Pipelines/RunActions.php:61`, `163`, `201`; `src/Pipelines/PipelineRunner.php:156`; `src/Transcoders/Ffmpeg/FfmpegTranscoder.php:138`; `src/Jobs/ProbeMedia.php:88`, `96`; `src/Jobs/RunRendition.php:79`; `src/Probe/ProbeResults.php:52`; `src/Embeds/EmbedRefreshes.php:52`; `src/Embeds/ImportedOriginal.php:39`; `src/Http/Resources/MediaResource.php:136`; `src/Concerns/HasMedias.php:291`, `307` | Skips or degrades |

Fix: type these as `Model&Contract` where `Models` already guarantees it, and keep the checks that tell a fake media apart.

### `OriginalReplacer` and `MediaIngestor`

`src/Ingest/OriginalReplacer.php:57` takes the concrete `MediaIngestor` and calls `accept()` (78), `write()` (112) and the static `MediaIngestor::metadata()` (249). An application that binds its own `Ingestor` changes `ingest()`, not `replaceOriginal()`. The `Ingestor` contract has only `ingest()`, which creates a media, so the replacer can't use it as it is (Q4).

### `monitoringScope()` off the contract

`MediathequeManager::monitoringScope()` (`src/MediathequeManager.php:74`) is in the facade's docblock (`src/Facades/Mediatheque.php:28`) and in architecture.md, but not in `Contracts\Mediatheque` nor in `MediathequeFake`. After `Mediatheque::fake()`, `Mediatheque::monitoringScope(…)` is a call to an undefined method. Fix: add it to the contract, and to the fake, which may store it and ignore it (the fake has no monitoring).

The scope lives in the `Monitoring` singleton (`src/ServiceProvider.php:58`, `src/Monitoring/Monitoring.php:34,44`). In a long-lived process it outlives the request or job that set it: in a queue worker always; under Octane when `Monitoring`, or the `MediathequeManager` singleton that resolves it from the container it was built with, was resolved before the application was cloned for the request. A scope set in a tenant middleware then narrows the next request to the previous tenant, or not at all if the next request sets none (Q5).

### Intentional, to document

- `src/Jobs/RunRendition.php:71`, `214`: the `ffmpeg` driver probes its outputs with `LocalProber::probePath()`, not the bound `Prober`, which may be remote (Eclair). Correct, but say so.
- `src/Compat/LegacyBindings.php:25-26`: compares 1.x bindings with the package's models, to honour them (upgrade.md).
- `src/Transcoders/TranscoderManager.php:27`, `src/ServiceProvider.php:52-56,62`: where concretes are bound.
- `src/Testing/MediathequeFake.php:102`, `424`, `832`, `985`; `src/Testing/InMemoryRecorder.php:161`: the fake works on its own models.

### Corrections to #181

- 9 of 210 files are `@internal` today (and 2 methods), not 8 of 204.
- `ProbeMedia` checks at 183 and 192, not 180; `PipelineRunner` at 103-104.
- Of the seven classes, only `ProbeMedia` and `PipelineRunner` throw "must extend". `EloquentRecorder` throws a misleading "gone"; `RunActions`, `RunRendition`, `OriginalReplacer` and `ImportedOriginal` skip silently, which is worse (a rendition queued for ever, runs not canceled).
- `hasJobWithStatus()` (334) and the static `snapshot()` and `UID_PREFIX` are also off the contract.

## Consumers

Branches: `laravel-folklore` `v2.x` (`946c19b`), `laravel-panneau` `v5.x` (`a7c3d5be`), `laravel-eclair` `main` (`1bcdb54`), `laravel-image` `v2.x` (`a0a4844`). `laravel-json-data` names no class of this package. Symbols marked ⚠ would be internal under this proposal.

### `laravel-folklore` (requires `^2.0.0-alpha.10`)

| Symbol | Where | Proposed |
|---|---|---|
| `Models\Media`, `Models\File` (extended) | `src/Folklore/Models/Media.php:19`, `Models/MediaFile.php:14`; set as `mediatheque.models.*` in `ServiceProvider.php:301-305` | Extension |
| `mediaFiles` relation | `Repositories/Medias.php:55,100,123`, `Eloquent/MediaReferences.php:255` | Public (model) |
| `Support\Models::media()` | `Repositories/Medias.php:48`, `ServiceProvider.php:311`, `Upgrade/Checks/StoredReferencesCheck.php`; written into generated code by `Console/InstallCommand.php:434` | Public |
| `Facades\Mediatheque`: `ingest()`, `replaceOriginal()` | `Repositories/Medias.php:94,117`, `Eloquent/MediaReferences.php:266` | Public |
| `Contracts\Models\Media`, `Contracts\Models\File` | `Http/Resources/MediaResource.php`, `Entities/Media*.php`, `Repositories/Medias.php` | Public |
| `Http\Resources\MediaResource` (extended) | `Http/Resources/MediaResource.php:28` | Extension |
| `References\MediaReference` (`tryParse`, `uid`, `legacy`), `Support\Uid::isValid()` | `Eloquent/MediaReferences.php:119-235` | Public |
| `Concerns\HasMedias` (`medias()`, `syncMedias()`), by name | `Models/Page.php`, `Models/Block.php`, `Eloquent/MediaUsagesSync.php:29,40,78`, `Upgrade/Upgrade.php:282,743,763` | Public |
| `Support\Traits\HasMedias`, by name | `Upgrade/Upgrade.php:43`, `Upgrade/Checks/MediasCheck.php` | Public, deprecated |
| `Jobs\ProbeMedia` (`Bus::fake`) | tests | Public (name) |
| ⚠ `Console\InstallCommand::migrations()` | `tests/TestCase.php:101` | Internal (Q6) |
| `ServiceProvider` | `tests/TestCase.php:156` | Public (name) |

Its configured models extend the package's; it leaves `models.pipeline_run` at the default. Option (a) doesn't affect it.

### Panneau 5, `laravel-panneau` (requires `^2.0.0-alpha.8@alpha`)

| Symbol | Where | Proposed |
|---|---|---|
| `Contracts\Mediatheque` (`ingest()`, `replaceOriginal()`), `Contracts\Models\Media`, `File`, `PipelineRun` | `src/Panneau/Mediatheque/MediathequeRepository.php:193,203`, `MediathequeResource.php`, `MediathequeFile.php` | Public |
| `Ingest\Source` | `MediathequeRepository.php`, `MediathequeFile.php` | Public |
| `Exceptions\FileRejected`, `MediaInUse`, `InvalidConfig` | `MediathequeRepository.php`, `MediathequeResource.php:251` | Public |
| `Enums\JobStatus`, `MediaStatus`, `PipelineStatus`; `Transcoders\TranscoderError` | `MediathequeResource.php:160-180` | Public |
| `Support\Models::media()` | `MediathequeRepository.php:71`, `MediathequeResource.php:79` | Public |
| `Support\MediathequeConfig`: `type()`, `types()`, `maxSize()`; `Support\TypeDefinition` | `MediathequeResource.php:242-251` | Public subset (Q3) |
| `Testing\Models\FakeMedia` (`instanceof`) | `MediathequeRepository.php:221` | Public |
| `mediaFiles`, `pipelineRuns` relations | `MediathequeRepository.php:112,150,237`, `MediathequeResource.php:162-165` | Public (model) |
| `Models\PipelineRun`, `Models\PipelineJob` (`forceFill` in fixtures) | `tests/Feature/Mediatheque/MediathequeLibraryTest.php:440,468` | Extension |

### `laravel-eclair` (requires `^2.0.0-alpha.11`)

| Symbol | Where | Proposed |
|---|---|---|
| `Contracts\Transcoder`, `Recorder`, `Prober`, `Models\PipelineRun`, `PipelineJob`, `File` | `src/Mediatheque/EclairTranscoder.php`, `Reconciler.php`, `EclairProber.php`, `Runs.php` | Public |
| `Transcoders\TranscoderManager::extend()` | `src/EclairServiceProvider.php:85-86` | Public |
| `Prober` decorated with `$app->extend()`; `Recorder` checked with `bound()` | `EclairServiceProvider.php:46,90` | Public (container bindings) |
| `Pipelines\Rendition` (`name`, `operation`, `options`), `PipelineDefinition::PROBE`, `Outputs`, `OutputFile` | `TaskOptions.php:40-53`, `Reconciler.php:39,71-108`, `Runs.php:31` | Public |
| `Transcoders\Capabilities`, `TranscoderError`; `Probe\ProbeOutcome`; `Enums\ProgressReporting`, `TranscoderErrorCode`, `Visibility`; `Metadata\MetadataKey` | `EclairTranscoder.php:70`, `EclairProber.php:64-77`, `ProbeMetadata.php` | Public |
| `Support\Models::pipelineRun()` with `pipelineJobs`, columns `uid`, `name`, `external_id` | `src/Mediatheque/Runs.php:21-33` | Public (model relation and columns) |
| ⚠ `Pipelines\PipelineRunner::run()` | `tests/Feature/Mediatheque/TranscoderTest.php:32,216` | Internal: use `Mediatheque::runPipeline()` / `importEmbed()` |
| `Jobs\ProbeMedia` (`dispatch_sync(new ProbeMedia($id))`) | `tests/Feature/Mediatheque/ProberTest.php:72,93` | ⚠ Public name, internal constructor (Q2) |
| ⚠ `Console\InstallCommand::migrations()` | `tests/MediathequeTestCase.php:47` | Internal (Q6) |
| `Models\Media`, `Models\File`, `Models\PipelineRun` | tests | Extension |

`src/MediathequeV1/` names 1.x classes (`Support\PipelineJob`, `Metadata\Value`): out of scope for 2.0.

### `laravel-image` 2

`src/Listeners/ClearMediaDerivatives.php:23-25,48-52` listens to `Events\MediaVisibilityChanged` and `Events\OriginalReplaced` by name and reads `$event->media->uid()`: Public. It receives this package's `media` resolver through its own `SourceResolver` contract (registered at `src/ServiceProvider.php:155` of this package); the resolver's name and the keys it accepts (`med_…`) are the API, `Images\MediaResolver` stays internal.

## Questions for the maintainer

1. **Models: (a) or (b)?**
   - (a) A configured model must extend the package's model. Check it at boot for the four `models.*` keys (tighten `MediathequeConfig::model()`, `src/Support/MediathequeConfig.php:53`, and call it when the provider boots, not only from `mediatheque:install`). The off-contract methods of `Models\PipelineRun` stay there, `@internal`. The package's own relations and columns are covered by the same rule, which is how the code already works. The model contracts stay for the fake and for reading.
   - (b) Add `runOptions()`, `isRefresh()`, `embedImport()`, `mainRendition()`, `nextPipeline()` to `Contracts\Models\PipelineRun` (compute `allJobsEnded()` and `hasJobWithStatus()` from `jobs()`), with contract tests, and implement them on `FakePipelineRun`. Variant: one method returning the run's snapshot as a readonly value object, so the contract doesn't grow with each snapshot key. Either way the relations and columns above still require the package's schema, so (b) doesn't free applications from extending the models.
   - This proposal leans to (a). Should the check apply to `models.media` and `models.file` too, given `LegacyBindings` and `laravel-folklore` already extend them?
2. **Implementations public or internal?** Proposed internal: `PipelineRunner`, `EloquentRecorder`, `RunActions`, `MediathequeManager`, `MediaIngestor`, `LocalProber`, `OEmbedProber`, `DiskUrlGenerator`, `FfmpegTranscoder` and its operations. An application that wants to decorate one (as `laravel-eclair` decorates the `Prober`) does it through the container and the contract. Is a public `FfmpegTranscoder::OPERATIONS` needed (0027 names it)? Are job constructors public, for tests that dispatch `ProbeMedia` themselves?
3. **`MediathequeConfig`.** Public subset (`types()`, `type()`, `maxSize()`, `binary()`, `pipelines()`, `pipeline()`) with the rest `@internal`, or a small read-only contract (`Contracts\Config`?) so the 659-line class stays internal? Panneau depends on it today.
4. **`OriginalReplacer` and the `Ingestor` contract.** The replacer needs ingest's validation and storage without creating a media. Options: add a method to `Ingestor` (`accept()`/`store()`, a contract break for implementers); route `replaceOriginal()` through the `Ingestor` with an option targeting an existing media; or extract an internal `IncomingFiles` used by both and document that `replaceOriginal()` follows `Mediatheque::replaceOriginal()`, not the `Ingestor`. The issue's "done when" assumes the first two.
5. **`monitoringScope()` in long-lived processes.** Keep the setter and document "call it once, from a service provider's `boot()`, with a closure that reads the current tenant when the query runs"? Or reset it per request (Octane's `RequestReceived`, a terminating callback)? Or make `Monitoring` scoped (`$app->scoped()`)? The first keeps the API; the last two need the manager to stop holding the container's `Monitoring`.
6. **`InstallCommand::migrations()`.** Two consumers load the migrations from it in their test cases. Make it public, or move it to a public helper (`Support\Migrations::paths()`)?
7. **HTTP and console classes.** Internal as proposed (the routes macro, gates, command names and options are the API)? `MediaResource` and `FileResource` public for extension, `PipelineRunResource` and `PipelineJobResource` internal with the dashboard?
8. **`HasMedias`.** Public with `medias()`, `media()`, `attachMedia()`, `syncMedias()`, `detachMedia()`; is the pivot table's shape (`medias_pivot`, `handle`, `order`) public too, since `laravel-folklore` reads its rows?
9. **Upgrade and compatibility layer.** Internal, with the public part being the commands, `rector.php` and the 1.x methods on the models until 3.0? `MetadataValue` and `MediaBuilder` are the only compat classes an application touches.
10. **Fakes.** Public: `MediathequeFake`, its models and `FakeTranscoder`; internal: the other fakes. Should Panneau's `instanceof FakeMedia` become a method (`Mediatheque::isFake()`), so the fake's models can stay internal?
11. **How to mark.** `@internal` on each class (PHPStan and IDEs warn consumers), plus a list of the public API in `architecture.md`? Or namespaces: move internals under `Folklore\Mediatheque\Internal\`? The first is cheaper and what the issue asks.
