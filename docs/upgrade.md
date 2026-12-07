# Upgrading from 1.x

> **Draft.** This guide is filled as 2.0 lands. The migration, `mediatheque:upgrade`, the reading of a 1.x config ([decisions/0024](decisions/0024-upgrade-conversion-rules.md)), the compatibility layer of the 1.x API and the Rector rules exist since [#139](https://github.com/folkloreinc/laravel-mediatheque/issues/139); the guide is completed as projects upgrade.

2.0 keeps the 1.x tables and converts them in place. A compatibility layer keeps the 1.x API working with deprecation notices until 3.0, so a project can upgrade first and clean up its code afterwards.

## Before you start

- The project runs **PHP 8.3+ and Laravel 12+** ([decisions/0001](decisions/0001-supported-versions.md)). Upgrade Laravel first if needed.
- The project requires a tagged 1.x release (`^1.1`), not `v1.1.x-dev`, and is on the latest one.
- Back up the database and know where the media files are stored.
- If the project uses `laravel-folklore`, check which of its versions supports mediatheque 2.0.
- The servers that run the queue have ffmpeg, and Poppler (`poppler-utils`) for the thumbnails of documents, which 1.x made with ImageMagick ([decisions/0025](decisions/0025-document-thumbnails-with-poppler.md)). Without Poppler, documents are ready without thumbnails, and their run fails with a message.
- **Documents get a thumbnail of their first page.** 1.x rendered every page; 2.0 renders the first. To keep 1.x's behaviour, set `count` to `'all'`, or a number of pages, in the `document` pipeline's `thumbnails`: `--config` and `--check` say so, and a 1.x document pipeline that isn't the 1.x default keeps every page.

## Steps

1. **Require the new version:** `composer require folklore/laravel-mediatheque:^2.0`. The 1.x `config/mediatheque.php` keeps working: the package reads it in the 2.0 shape, with a deprecation notice, and makes each 1.x source a Laravel disk of the same name, unless you define one. If a disk you define, or Laravel's own `public`, doesn't store files where the source of the same name did, it logs a warning: define that disk as the source was (the default `public` source of 1.x in 2017 and 2018 was `public/files`, served at `/files`).
2. **Check the database:** `php artisan mediatheque:upgrade --check`. It changes nothing, and runs before the migration as well as after it. It lists:
   - orphan rows (runs, metadata, attachments of deleted media, jobs of deleted runs, files that nothing attaches) that block the foreign keys: the upgrade removes them, and never deletes a stored file;
   - usages (rows of `medias_pivot`) of models that no longer exist, by morph type: 1.x `HasMedias` didn't detach a deleted model's media, and these rows would keep their media in use, and protected from deletion, for ever. The upgrade removes them. A type resolves to a model through the morph map or as a class name, and its owners are read without global scopes, so a soft-deleted owner keeps its usages. An owner is missing only when the database finds none for the row's id (its collation decides, for string keys). The check lists the rows by type, out of the type's rows. The rows of a type that resolves to no model are listed and left: delete them yourself if their models are gone. A type none of whose owners exists is left too, since its class may no longer name the models that wrote the rows (a morph alias given to another model, a key that changed): check it, then pass it to `--accept-missing-owner-type` (`--accept-missing-owner-type=page`, once per type). The rows of a type whose key can't hold their ids (integer keys and ids that are not, or ids the database can't cast to the key's type) are left and listed too ([#149](https://github.com/folkloreinc/laravel-mediatheque/issues/149));
   - 1.x sources that the disk of the same name doesn't store as they did;
   - the morph types of metadata and runs that are neither media nor files: if 1.x wrote your media as `App\Models\Media`, pass `--media-morph="App\Models\Media"` to every `mediatheque:upgrade` command (and `--file-morph` for files). The conversion refuses to start while metadata has such a type, unless you pass `--accept-unknown-morphs`;
   - runs whose serialized definition can't be read, and 1.x jobs with no 2.0 operation (custom classes, `WebFonts`, `MediaConvert`): their runs keep them in their history;
   - handles that don't follow the 2.0 rule;
   - files without a `source`, which 1.x stored on its default source, and the source they get;
   - files attached to models other than media through `files_pivot`, and files attached to several media;
   - media whose type has no 2.0 renditions: 1.x made web fonts of `font` media, and 2.0 has no rendition for fonts. Their files are kept;
   - with `--references` (step 4), the references to media by id in the application's JSON columns, by column and by path, as `--reference-path` takes them (`films.data.gallery.*`, where `*` is the index of a list), and the ids that match no media. Compare the paths with those where the application stores references.
3. **Publish and run the migration:** `php artisan mediatheque:install --upgrade`, then `php artisan migrate`. The migration adds columns; it renames no table and converts no data.
4. **Drain the queue**, then **convert the data:** `php artisan mediatheque:upgrade`. It gives files without a `source` the default source (`config('mediatheque.source')`), where 1.x stored them, and their media, splits grouped handles into handle and index, backfills `uid`, copies metadata into JSON, converts runs to the new statuses and JSON definitions, removes orphan rows and the usages of models that no longer exist, and adds the foreign keys. It converts in batches (`--batch=500`), one transaction each: run it again to resume, or to check that nothing is left. A run that hadn't ended is `canceled`. The conversion overwrites a few 1.x columns that 2.0 reuses (`files.handle`, and a run's `definition`, `name`, `pipelinable_type` and `progress`): to go back to 1.x, restore your backup.

   **References stored by id.** 2.0 exposes media by uid. Projects on `laravel-folklore` or `laravel-json-data` rewrite the references in the columns their models cast with `JsonDataCast` with their own tools, which follow the models' declarations and the key the front ends read, not with `--references`. On `laravel-folklore`, follow [its upgrade guide](https://github.com/folkloreinc/laravel-folklore/blob/v2.x/docs/upgrade.md) once this one is done: `folklore:upgrade` keeps the `medias://<id>` references that 1.x stored, which its front ends read, and sets `site.medias.reference_key` to `medias`; they move to `media://<uid>` later, with `json-data:rewrite-references --from=medias --to=media`, once the front ends read both. On `laravel-json-data` alone, `json-data:rewrite-references --from=media --from-column=id --to=media` rewrites `media://<id>`. `--references` refuses a column that a model of `app/Models` casts with `JsonDataCast` (pass `--accept-json-data-columns` to rewrite it anyway, at every path), and, when `laravel-json-data` is installed, reminds you of its tool for the columns of other models, a package's for instance, which it can't see.

   Name the other JSON columns that store references to media by id (`media://12`, or `medias://12`), those no model casts with `JsonDataCast`, with `--references`, to `--check` and to the conversion: `php artisan mediatheque:upgrade --references=films.data`. Once the uids are backfilled, every string value that is exactly `media://<id>` or `medias://<id>`, at any depth of the JSON, becomes `media://<uid>` (`--reference-key=*` sets other schemes than `media` and `medias`). The columns are read as raw JSON, with no model or global scope, on the media's connection, and rows are written by their `id`, in batches, one transaction each, with the encoding of Laravel's `array` and `json` casts. An id that matches no media is left as it is, and listed. A uid is never digits: run it again to resume, or to check that nothing is left.

   **Don't name a column that holds documents of another format** with their own `media://<id>` references, resolved within the document and not in your mediatheque: `--references` can't tell them apart, `--check` counts them as soon as a media has that id, and the conversion would point them to unrelated media. Leave such a column out, or limit its rewrite to the paths where the application stores its references with `--reference-path=table.column.path`, once per path: `--references=films.data --reference-path=films.data.gallery.* --reference-path=films.data.blocks.*.media`. A `*` matches one key, or the index of a list. In a column with `--reference-path`, references at other paths are left as they are, and listed by path.
5. **Compute the checksums:** `php artisan mediatheque:upgrade --checksums`. 1.x stored no checksum, and the URLs that `laravel-image` makes for a media (thumbnails, resized images) take their version from the checksum of its file ([decisions/0013](decisions/0013-media-resolver-for-laravel-image.md)): until its file has one, a converted media has no such URL, and what falls back on its original, like Panneau's thumbnails, shows the image in full size. It reads each stored file without a checksum once from its disk, in batches (`--batch`), and writes only its `checksum`: no file is moved or deleted. It lists the files it can't read, which keep none: restore them or fix their source, then run it again, which reads only the files that still have none. It reads every file, videos included, so it can take a while on a remote disk. **A project converted with an earlier alpha** runs this step once it requires this version ([#220](https://github.com/folkloreinc/laravel-mediatheque/issues/220)).
6. **Update the config:** `php artisan mediatheque:upgrade --config` rewrites `config/mediatheque.php` with only the project's overrides, in the 2.0 shape, and keeps the 1.x file in `config/mediatheque.php.1x.bak`. It reads the file as it is written, not as this machine's `.env` makes it: a key whose 1.x value is an `env()` call keeps that call, with the 1.x file's default (`'ffmpeg' => env('FFMPEG_BIN', '/usr/local/bin/ffmpeg')`), and the environment variables the rewritten file no longer reads are listed, with the lines whose code reads this machine otherwise (`config()`, `getenv()`, a `require`). The disks it prints have values, not the `env()` calls of the 1.x sources. It prints the disks to add to `config/filesystems.php` for the 1.x sources (those the package made disks of when it booted with the 1.x file included), and what it dropped. A source is a Laravel disk in 2.0: the URL prefix of a 1.x source (`sources.*.url`), a CDN for instance, becomes its disk's `url`.

   A pipeline's renditions replace the package's defaults as a whole, so the options of the 1.x jobs are written with them where 2.0 has one: `max_width` and `max_height` of `H264` and `WebM`, their `resize` (`['720', '-2']` is a `max_width` of 720, `['-2', '720']` a `max_height`), their `quality` as `crf`, and the `width`, `height` and `color` of `Audio\Thumbnails` as `audio.waveform`'s. 2.0 fits a video in `max_width` and `max_height` and never upscales it, where a 1.x `resize` did. The options it can't write (`parameters`, `audio_codec`, `in_middle`, `zoom`, background colors…) are listed by path: check those renditions. A 1.x pipeline left as the 1.x default gets the 2.0 default, unless the 2.0 default makes renditions that 1.x didn't and 2.0 runs every job of the 1.x one: the 1.x `audio` pipeline only drew a waveform, and the 2.0 one also transcodes audio to MP3, so it is written as 1.x ran it.
7. **Run the Rector rules:** `composer require --dev rector/rector`, then `vendor/bin/rector process app --config vendor/folklore/laravel-mediatheque/rector.php` (add `--dry-run` to see the changes first). They rename the 1.x trait, and rewrite `getFile('thumbnails.0')` to `file('thumbnails', 0)`, `hasFile('h264')` to `file('h264') !== null`, `getMetadatas()->get('width')->getValue()` and `getMetadata('width')->getValue()` to `metadata('width')`, `runPipeline($name)` to `Mediatheque::runPipeline($media, $name)`, `getOriginalFile()` to `original()`, a media's `getUrl()` to `original()?->url()` and a file's to `url()`, on expressions typed as media and files. They rewrite handles and metadata names written in the code only: one known at runtime may be a 1.x handle (`thumbnails.0`) or name (`colors`), which the 2.0 methods don't read. They leave those calls, `getFiles()`, whose keys are 1.x handles, `setOriginalFile()`, an ingest or a replacement, and `font_family_name`, which `font_names` lists: the compatibility layer keeps them working.
8. **Routes.** 2.0 has no upload routes ([decisions/0018](decisions/0018-ingest-only.md)). If the project used the package's upload routes, take files in its own routes, or Panneau 5's, and call `Mediatheque::ingest()`.
9. **Run the project's tests**, upload a file of each type, and check pages that show media.
10. **Fix the deprecations** at your own pace. They are logged on the `deprecations` channel.
11. **Later:** `php artisan mediatheque:upgrade --cleanup` drops the unused EAV `metadatas` table once you have checked the converted data. It refuses while the table holds metadata that no converted media or file has, and lists it.

## What changes

### Schema

| 1.x | 2.0 |
|---|---|
| `medias.id` exposed | `medias.uid` (`med_…`) exposed; `id` stays internal |
| — | `medias.status`, `visibility`, `metadata`, `transform`, `derived_from_id`, `deleted_at` |
| `files.source` null for the default source | The default source, written in the column: a file without a source has no URL, since 2.0 never guesses a file's disk |
| `files_pivot` links files to media | `files.media_id`, from the first media `files_pivot` attaches the file to; `files_pivot` is no longer used |
| `files.mime` 50 characters, `size` 32-bit | 255 characters, 64-bit |
| `files.handle` `thumbnails.0`, or only the pivot's handle | `handle` `thumbnails`, `index` 0, `role` (`original`, `thumbnail` for handles starting with `thumbnail`, `poster`, else `main`) |
| `metadatas` EAV table | `metadata` JSON on media and files; a file's `width`, `height` and `duration` in its columns |
| Metadata names `font_family_name`, `colors` | [Canonical keys](architecture.md#metadata-keys) `font_names`, `palette` |
| Any handle | A letter first, 64 characters at most ([decisions/0011](decisions/0011-renditions-on-remote-transcoders.md)): `--check` lists the handles that break the rule; rename those renditions |
| `pipelines.definition` serialized | JSON snapshot of the renditions the run ran (a custom job is the operation `v1.job`, with its class); `status`, `attempts`, `error` |
| `started`, `ended`, `failed` booleans | `status` enum: `completed`, `failed`, or `canceled` for what hadn't ended |
| No foreign keys | Foreign keys on files, pipeline jobs and pivots |

Existing media become `public` and `ready` (or `failed` if their last pipeline failed). Their files and URLs don't move. The 1.x columns stay until 3.0, and the columns that every row of a new install has (`uid`, a run's `transcoder`) are nullable on upgraded tables.

### API

| 1.x | 2.0 | Compatibility layer |
|---|---|---|
| `Folklore\Mediatheque\Support\Traits\HasMedias` | `Folklore\Mediatheque\Concerns\HasMedias` | Alias, with the 2.0 methods |
| `$model->medias()->sync($ids)`, `attach($id, ['handle' => …])` | `$model->syncMedias([$handle => $ids])`, `attachMedia($media, $handle)`: by handle ([decisions/0020](decisions/0020-attachments-by-handle-and-usages.md)) | The relation keeps working |
| `$media->getFile('h264')`, `hasFile()`, `getFiles()`, `getOriginalFile()`, `getThumbnails()` | `$media->file('h264')`, `files()`, `original()`, `thumbnail()` | Deprecated proxies; `getFiles()` is keyed by 1.x handle |
| `$media->getFile('thumbnails.0')` | `$media->file('thumbnails', 0)` | 1.x handles still resolve |
| `$media->files`, `with('files')`, `load('files')` (the relation) | `$media->files()`, a method of the contract; the relation is `mediaFiles` | Deprecated: the property reads the media's files, and eager loading `files` loads `mediaFiles`. `$media->files()` is no longer a relation: `$media->files()->where(…)` breaks |
| `$file->getHandle()`, `$file->getUrl()` | `$file->handle()` and `index()`, `$file->url()` | Deprecated proxies |
| `$media->setOriginalFile($path, $extraData)` | `Mediatheque::ingest($path)`, `$media->replaceOriginal($source)` | Deprecated proxy: ingests on an unsaved media, with the attributes set before and `$extraData`'s `name` and `data`; replaces the original of a saved one |
| `$media->getMetadatas()->get('width')->getValue()`, `getMetadata('width')` | `$media->metadata('width')` | Deprecated proxies; `font_family_name` and `colors` read `font_names` and `palette` |
| `$media->runPipeline($name)` | `Mediatheque::runPipeline($media, $name)` | Deprecated proxy |
| `$media->getUrl()` (the original's URL) | `$media->original()?->url()`; `$media->url()` is the main rendition's, else the original's | Deprecated proxy: the original's URL, as in 1.x |
| `app(TypeFactory::class)->typeFromPath($path)->newModel()` | `Mediatheque::ingest($path)` | Deprecated proxy: `Contracts\Type\Factory`, over the 2.0 types |
| `medias://{id}` references | `media://med_…` | `medias://` still resolves |
| Contracts bound with `app()->bind()` | Models set in `config('mediatheque.models')` | A binding of the media or file contract is honored while the config names the package's model. The bound class must extend the package's model, as 1.x models did |
| `Support\PipelineJob` subclasses, `Pipeline::fromJobs()` | Operations of the `ffmpeg` transcoder in `transcoders.ffmpeg.operations`, run with `Mediatheque::runPipeline(…, options: […])` | Manual (see below) |
| `Route::mediatheque()` loaded by default | No upload routes: the application takes files and calls `ingest()` | — |
| `media()` helper | `Mediatheque::ingest()` | Removed |

Each deprecated use is reported once per process, as an `E_USER_DEPRECATED` error that Laravel logs on the `deprecations` channel (`LOG_DEPRECATIONS_CHANNEL`).

### Custom pipeline jobs

A 1.x `PipelineJob` subclass becomes an operation of the `ffmpeg` transcoder, and a one-off pipeline (`Pipeline::fromJobs([...])` with options built for the run) becomes a configured pipeline run with options ([decisions/0027](decisions/0027-custom-operations-and-run-options.md)):

1. Implement `Folklore\Mediatheque\Transcoders\Ffmpeg\Operation`: `extension()` gives the extension of the files it writes, and `run()` receives an `OperationContext` (the local input, an output directory, the rendition and its options, the media's metadata, a progress callback and the timeout) and returns the `LocalOutput`s it wrote in the directory. It throws `OperationFailed` with an error code to fail. The driver copies the input to the worker, writes the outputs under the run's prefix with the media's visibility, probes them, reports to the recorder and removes the temporary files. Implement `ChecksRequirements` too to check options before the input is copied, and run ffmpeg with `Transcoders\Ffmpeg\Ffmpeg`, which finds it in `binaries.ffmpeg`.
2. Register it under a name of yours in `transcoders.ffmpeg.operations`. The name can't be a built-in operation's:

   ```php
   'transcoders' => [
       'ffmpeg' => [
           'operations' => [
               'app.bumper' => App\Media\Bumper::class,
           ],
       ],
   ],
   ```

3. Name it in a rendition of a pipeline of its own, with a role other than `main`, so that ingest doesn't run it and its failure doesn't fail the media:

   ```php
   'pipelines' => [
       'bumpers' => [
           'transcoder' => 'ffmpeg',
           'renditions' => [
               'bumper' => ['op' => 'app.bumper', 'role' => 'bumper', 'duration' => 3],
           ],
       ],
   ],
   ```

4. Run it with the options of the run, keyed by rendition. They replace the rendition's options of the same name:

   ```php
   $run = Mediatheque::runPipeline($media, 'bumpers', options: ['bumper' => ['title' => $title]]);
   ```

   The run records them in its JSON snapshot: a queue retry and `Mediatheque::retry($run)` produce the rendition with them. Running the pipeline again with the same options produces nothing; with other options, or none, it produces the rendition again and replaces its file. Its status is the run's (`$run->status()`, `progress()`), which the dashboard shows. The package checks that options are JSON, nothing more: options built from a request or by an agent are validated by the operation, as any command it runs.

Custom operations run only on the `ffmpeg` driver: a pipeline on another transcoder that names one is refused when the run is created.

A media keeps one file per rendition. An output that is a media of its own, which the application lists and deletes apart from the one it was made from, stays in the application: a queued job of the application produces it and calls `Mediatheque::ingest()` with it.

### JSON

The package's `MediaResource` uses `uid` as `id` and returns `files` as an object keyed by handle ([decisions/0010](decisions/0010-json-resource.md)). It has no 1.x shape: front ends that expect the 1.x `laravel-folklore` shape get it from `laravel-folklore`'s own resource.
