# Public API of 2.0

- Status: **decided** on 2026-12-02 ([#181](https://github.com/folkloreinc/laravel-mediatheque/issues/181)): the statuses below, as amended by the [decisions](#decided). The marking in code (`@internal`, boot checks, contract changes) comes in later pull requests; until then, the code is as described.
- References: `v2.x` at `104a8d4` (after #192, #193, #196, #197, #198). Line numbers are those of that commit. Two files added since, `Support/Docs` and `Support/OwnerlessUsages` (#149), are in the tables.

Once 2.0 is tagged, semver covers the public API: a break of it waits for 3.0. Today nothing says what that API is. 9 classes of the 210 files of `src/` are marked `@internal` (and 2 methods), so every other class, including the Eloquent recorder, the pipeline runner and the config reader, would be frozen by the tag.

## The rule

A class is **public** when it is one of:

- a contract (`Contracts\`), the facade, `MediathequeFake` and the fakes its methods return;
- a value a public method takes or returns: `Source`, `IngestOptions`, `Rendition`, `Outputs`, `ProbeOutcome`, `TranscoderError`, the monitoring value objects…;
- an enum, an event, an exception;
- a model (public **for extension**: applications subclass it);
- an extension point documented in [architecture.md](architecture.md#extension): `TranscoderManager::extend()`, the `ffmpeg` driver's `Operation` and what it receives, `HasMedias`, the JSON resources;
- a class a known consumer uses outside its tests (`laravel-folklore`, Panneau 5, `laravel-eclair`, `laravel-image`; see [Consumers](#consumers)).

Everything else is `@internal`: it may change in any release. The guiding rule is to keep the public API as small as possible: public only when the docs tell an application to use it or a known consumer needs it outside its tests. Promoting a class or a method later is additive. A public class can have `@internal` methods, listed below; a method stays public only if one of the criteria above needs it.

Three kinds of names are public without their class being so: artisan commands and their options, config keys, and the names of operations (`video.transcode`), pipelines and resolvers (`media`). Queued jobs are a special case: their class name and serialized properties must survive a deploy while jobs are in the queue, and tests fake them by name (`Bus::fake([ProbeMedia::class])`), so the class name is public and the rest is internal.

Statuses below: **Public**, **Extension** (public for extension: subclassing is supported, and protected members are API), **Internal**. "already" marks what is `@internal` today.

## Classes

212 files: **104 Public** (5 of them by name only, the jobs), **7 Extension**, **101 Internal** (10 already marked; 2 more methods are marked in classes that become internal anyway).

### `Contracts/` (13)

| Class | Status | Reason |
|---|---|---|
| `Mediatheque` | Public | Entry point behind the facade. Missing `monitoringScope()` ([below](#monitoringscope-off-the-contract)) |
| `Ingestor` | Public | Bound in the container; documented to be replaced |
| `Prober` | Public | Bound; `laravel-eclair` decorates it |
| `Recorder` | Public | Drivers report through it (`laravel-eclair`) |
| `Transcoder` | Public | Implemented by drivers (`laravel-eclair`) |
| `UrlGenerator` | Public | Bound; documented to be replaced |
| `UrlSigner` | Public | Set by disk in `urls.signers`; the application writes it (#129) |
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
| `PipelineRun` | Extension | `models.pipeline_run`. Relations `pipelinable()`, `pipelineJobs()`. **Internal:** `snapshot()`, `UID_PREFIX`, `hasJobWithStatus()`; `runOptions()`, `isRefresh()`, `embedImport()`, `mainRendition()`, `nextPipeline()`, `allJobsEnded()` (D1) |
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
| `PipelineDefinition` | Public, `PROBE` only (D3) | `laravel-eclair` reads the constant `PROBE`, the name of the probe run. No public method returns a definition once `pipelines()` and `pipeline()` are internal. **Internal:** every other member |
| `Outputs`, `OutputFile` | Public | Arguments of `Recorder::completed()`; `laravel-eclair` builds them |
| `Processing` | Public | Returned by `Media::processing()` |
| `PipelineRunner` | Internal | Behind `runPipeline()` (D2) |
| `EloquentRecorder` | Internal | The bound `Recorder` (D2) |
| `RunActions` | Internal | Behind `retry()`, `cancel()`, `refresh()`, `probeAgain()` |
| `Progress`, `Span` | Internal | Computations of the run's progress and of `start`/`duration` |
| `RunFailure` | Internal (already) | |

### `Probe/` (7)

| Class | Status | Reason |
|---|---|---|
| `ProbeOutcome` | Public | Returned by `Prober::probe()`; `laravel-eclair` builds it |
| `LocalProber`, `OEmbedProber` | Internal | The bound `Prober` and its embed half (D2) |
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
| `Ffmpeg/FfmpegTranscoder` | Internal | Reached as the `ffmpeg` driver. `OPERATIONS` is named in 0027: the list of built-in names is documentation, not a constant to read (D2) |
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

### `Support/` (12)

| Class | Status | Reason |
|---|---|---|
| `Models` | Public | The configured model classes; used by `laravel-folklore` (also in code its installer writes), Panneau and `laravel-eclair`. **Internal:** `table()` |
| `Uid` | Public | `laravel-folklore` validates uids with `isValid()` |
| `MediaUsage` | Public | `Media::usages()` |
| `TypeDefinition` | Public | Returned by the config's types; Panneau reads it |
| `MediathequeConfig` | Public, subset (D3) | Panneau reads `types()`, `type()`, `maxSize()`; 0027 tells custom operations to use `binary()`. Public: those four only. **Internal:** every other method, `pipelines()` and `pipeline()` included |
| `Traits/HasMedias` | Public, deprecated | 1.x name, alias until 3.0 |
| `Binaries`, `ConfigMerger`, `LocalCopy`, `LocalFiles` | Internal | |
| `Docs` | Internal | Links to the docs in messages |
| `OwnerlessUsages` | Internal (already) | Behind `mediatheque:upgrade` and `mediatheque:prune --usages` (#149) |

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

- `Console/`: `InstallCommand`, `PruneCommand`, `RefreshEmbedsCommand`, `StatusCommand`, `UpgradeCommand`. `InstallCommand::migrations()`, which `laravel-folklore`'s and `laravel-eclair`'s test cases use, gets a public helper instead (D6).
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
| `src/Pipelines/EloquentRecorder.php:122`, `238`, `259` | `isRefresh()` on probe runs | (unreachable after 182) | Contract method, or read from the snapshot (D1) |
| `src/Pipelines/EloquentRecorder.php:125` | `nextPipeline()` after a probe | (idem) | Idem |
| `src/Pipelines/EloquentRecorder.php:425`, `432-433` | `allJobsEnded()`, `hasJobWithStatus()` | (idem) | Compute from `jobs()`, which the contract has |
| `src/Pipelines/EloquentRecorder.php:467` | `mainRendition()` decides the media's status | (idem) | Stays on the model, `@internal`, on a run typed `Model&Contract` (D1) |
| `src/Pipelines/RunActions.php:192-196` (`fresh()`) | Reloads the run for `retry()`, `cancel()`, `refresh()` (49, 108, 138) | Returns null: the three actions do nothing and return null/false | Contract type |
| `src/Pipelines/RunActions.php:74`, `77` | `runOptions()`, `embedImport()` on retry | (unreachable) | Stays on the model, `@internal`, on a run typed `Model&Contract` (D1) |
| `src/Pipelines/RunActions.php:184` | `nextPipeline()` of the last probe, for `probeAgain()` | The media is probed again without the pipeline ingest chose | Idem |
| `src/Jobs/RunRendition.php:159` | Loads the run of an `ffmpeg` job | Returns early: **the rendition stays `queued` for ever** | Contract type |
| `src/Ingest/OriginalReplacer.php:281` | Cancels the runs in progress on replacement | Skips them: old runs keep running and record over the new original | Contract type |
| `src/Ingest/OriginalReplacer.php:367` | `nextPipeline()` of the last probe | The new original loses the chosen pipeline | Stays on the model, `@internal`, on a run typed `Model&Contract` (D1) |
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

`src/Ingest/OriginalReplacer.php:57` takes the concrete `MediaIngestor` and calls `accept()` (78), `write()` (112) and the static `MediaIngestor::metadata()` (249). An application that binds its own `Ingestor` changes `ingest()`, not `replaceOriginal()`. The `Ingestor` contract has only `ingest()`, which creates a media, so the replacer can't use it as it is (D4).

### `monitoringScope()` off the contract

`MediathequeManager::monitoringScope()` (`src/MediathequeManager.php:74`) is in the facade's docblock (`src/Facades/Mediatheque.php:28`) and in architecture.md, but not in `Contracts\Mediatheque` nor in `MediathequeFake`. After `Mediatheque::fake()`, `Mediatheque::monitoringScope(…)` is a call to an undefined method. Fix: add it to the contract, and to the fake, which may store it and ignore it (the fake has no monitoring).

The scope lives in the `Monitoring` singleton (`src/ServiceProvider.php:58`, `src/Monitoring/Monitoring.php:34,44`). In a long-lived process it outlives the request or job that set it: in a queue worker always; under Octane when `Monitoring`, or the `MediathequeManager` singleton that resolves it from the container it was built with, was resolved before the application was cloned for the request. A scope set in a tenant middleware then narrows the next request to the previous tenant, or not at all if the next request sets none (D5).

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
| ⚠ `Console\InstallCommand::migrations()` | `tests/TestCase.php:101` | Internal: use the public helper (D6) |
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
| `Support\MediathequeConfig`: `type()`, `types()`, `maxSize()`; `Support\TypeDefinition` | `MediathequeResource.php:242-251` | Public subset (D3) |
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
| `Jobs\ProbeMedia` (`dispatch_sync(new ProbeMedia($id))`) | `tests/Feature/Mediatheque/ProberTest.php:72,93` | ⚠ Public name, internal constructor (D2) |
| ⚠ `Console\InstallCommand::migrations()` | `tests/MediathequeTestCase.php:47` | Internal: use the public helper (D6) |
| `Models\Media`, `Models\File`, `Models\PipelineRun` | tests | Extension |

`src/MediathequeV1/` names 1.x classes (`Support\PipelineJob`, `Metadata\Value`): out of scope for 2.0.

### `laravel-image` 2

`src/Listeners/ClearMediaDerivatives.php:23-25,48-52` listens to `Events\MediaVisibilityChanged` and `Events\OriginalReplaced` by name and reads `$event->media->uid()`: Public. It receives this package's `media` resolver through its own `SourceResolver` contract (registered at `src/ServiceProvider.php:155` of this package); the resolver's name and the keys it accepts (`med_…`) are the API, `Images\MediaResolver` stays internal.

## Decided

Decided on 2026-12-02. Each item names the pull requests to come; none is implemented yet.

1. **Models: option (a), for the four `models.*` keys.** A configured model (`media`, `file`, `pipeline_run`, `pipeline_job`) must extend the package's model. The provider checks it when it boots and throws an `InvalidConfig` that names the key and the class to extend (`MediathequeConfig::model()`, which today accepts any Eloquent model that implements the contract). The check runs after `LegacyBindings` has applied the 1.x bindings, which also happens when the application has booted. The off-contract methods of `Models\PipelineRun` (`runOptions()`, `isRefresh()`, `embedImport()`, `mainRendition()`, `nextPipeline()`, `allJobsEnded()`, `hasJobWithStatus()`, `snapshot()`, `UID_PREFIX`) stay on the model, `@internal`. The model contracts stay, for the fake and for reading. Every `instanceof Models\PipelineRun` that skips silently ([above](#pipelinerun-methods-off-the-contract)) and the two that throw "must extend" become the type `Model&Contract` that `Models` guarantees once the boot check exists.
2. **Implementations are `@internal`**, as listed: `PipelineRunner`, `EloquentRecorder`, `RunActions`, `MediathequeManager`, `MediaIngestor`, `LocalProber`, `OEmbedProber`, `DiskUrlGenerator`, `FfmpegTranscoder` and its operations. `FfmpegTranscoder::OPERATIONS` is not public: the list of built-in names is documentation ([0027](decisions/0027-custom-operations-and-run-options.md)). The jobs' class names are public, and their constructors `@internal`: consumers' tests go through the public entry points (`Mediatheque::runPipeline()`, `ingest()`, `probeAgain()`), not `new ProbeMedia($id)` or `PipelineRunner::run()`.
3. **`MediathequeConfig`: public `types()`, `type()`, `maxSize()` and `binary()` only.** Every other method is `@internal`, `pipelines()` and `pipeline()` included, since no consumer reads them. No config contract. `TypeDefinition`, which `type()` and `types()` return, stays public. `PipelineDefinition` stays public for the constant `PROBE` only, which `laravel-eclair` reads (`src/Mediatheque/Reconciler.php:71`, `src/Mediatheque/Runs.php:31`); its other members are `@internal`. `Rendition` stays public: `PipelineRun::renditions()` returns it, and `laravel-eclair` reads its `name`, `operation` and `options`.
4. **`OriginalReplacer`: an internal service, shared with the ingestor.** The validation and storage that `MediaIngestor` and `OriginalReplacer` share move to an internal class that both use, so the replacer no longer depends on the concrete `MediaIngestor`. The `Ingestor` contract keeps `ingest()` only. The docs say that `replaceOriginal()` doesn't go through a custom `Ingestor`: an application that binds its own changes `ingest()`, not `replaceOriginal()`.
5. **`monitoringScope()` on the contract, and a scope per request.** `monitoringScope()` is added to `Contracts\Mediatheque` and to `MediathequeFake`, which keeps it and ignores it. The scope becomes request-scoped state: `Monitoring` is bound with `scoped()`, and the manager resolves it on each call instead of holding the instance. A test checks that a scope set in one request, or in one job, doesn't reach the next one in a reused worker.
6. **Migrations for tests: a public helper.** A small public class gives the paths of the package's migrations, for the test cases of the packages built on it (`Support\Migrations::paths()`, or the name that fits when it is written). `InstallCommand` stays `@internal`, `migrations()` included. `laravel-folklore` (`tests/TestCase.php:101`) and `laravel-eclair` (`tests/MediathequeTestCase.php:47`) move to it.
7. **HTTP and console classes are `@internal`**, as listed. Their public parts are the command names and options, `Route::mediathequeDashboard()` and the dashboard's gates. `MediaResource` and `FileResource` are public for extension. `PipelineRunResource` and `PipelineJobResource` are `@internal`, with the dashboard.
8. **`HasMedias`: its five methods are public** (`medias()`, `media()`, `attachMedia()`, `syncMedias()`, `detachMedia()`), and the shape of the pivot table is not. `laravel-folklore` (`v2.x`) reads the pivot's columns in two places:
   - `src/Folklore/Eloquent/MediaUsagesSync.php:62`, at run time: `wherePivot('handle', 'json')` on the `medias` relation, for the keys of the media under its handle. `medias('json')->modelKeys()` already gives them through the public API, so this needs no new method.
   - `src/Folklore/Upgrade/Upgrade.php:748-765` (`walkMediaPivotRows()`), for the upgrade from 1.x: it counts, then deletes, a model's rows **without a handle** for some media (`newPivotStatement()`, `whereNull('handle')`), after syncing those media under the `json` handle. No public method covers rows without a handle: `detachMedia($media)` removes the media from every handle. The smallest method that covers it is `HasMedias::detachMediaWithoutHandle(array $media, bool $pretend = false): int`. It removes the rows that 1.x wrote without a handle for these media, or only counts them with `$pretend`, and returns their number. It belongs with the 1.x compatibility layer and is deprecated until 3.0, since 2.0 writes no such rows. To be designed with `laravel-folklore`, in linked issues.
9. **The upgrade and compatibility layer is `@internal`**, as listed. Its public parts are the commands, `rector.php` and the 1.x methods on the models until 3.0. `MetadataValue` is public and deprecated; `MediaBuilder` is public for extension and deprecated.
10. **Fakes, as listed.** `MediathequeFake`, its models (`FakeMedia`, `FakeFile`, `FakePipelineRun`, `FakePipelineJob`) and `FakeTranscoder` are public, with `@internal` constructors. `FakeIngestor`, `FakeProber`, `FakeUrlGenerator` and `InMemoryRecorder` are `@internal`. No `isFake()`. Panneau checks `instanceof FakeMedia` outside its tests (`src/Panneau/Mediatheque/MediathequeRepository.php:221`), which is to be removed on Panneau's side.
11. **Marking: `@internal` on each class** (and on the internal methods of public classes), plus the list of the public API in [architecture.md](architecture.md). No move to an `Internal\` namespace.

### Done when (replaces the list in #181)

- [ ] `@internal` is on every class and method this document lists as internal, and `architecture.md` lists the public API.
- [ ] The four `models.*` keys are checked when the provider boots, with an `InvalidConfig` that names the class to extend. No package class checks `instanceof` against a concrete model or skips a model that isn't one.
- [ ] `OriginalReplacer` and `MediaIngestor` share an internal service. The docs say that `replaceOriginal()` doesn't go through a custom `Ingestor`.
- [ ] `monitoringScope()` is on `Contracts\Mediatheque` and on `MediathequeFake`, with a test that calls it after `Mediatheque::fake()`. A test shows that a scope doesn't outlive its request or job in a reused worker.
- [ ] A public helper gives the paths of the migrations, and `laravel-folklore` and `laravel-eclair` use it.
- [ ] `HasMedias::detachMediaWithoutHandle()`, or what is agreed with `laravel-folklore`, replaces its direct reads of the pivot.
