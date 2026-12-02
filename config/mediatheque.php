<?php

use Folklore\Mediatheque\Models\File;
use Folklore\Mediatheque\Models\Media;
use Folklore\Mediatheque\Models\PipelineJob;
use Folklore\Mediatheque\Models\PipelineRun;

return [
    /*
    |--------------------------------------------------------------------------
    | Table prefix
    |--------------------------------------------------------------------------
    |
    | The prefix of the package's tables. 2.x keeps the 1.x tables and their
    | names, so an upgraded application keeps its own prefix here.
    |
    */
    'table_prefix' => 'mediatheque_',

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    |
    | The Eloquent models the package uses. Extend them to add your own
    | columns, scopes and relations, and set your classes here. Each must be
    | the package's model or extend it: the application refuses to boot
    | otherwise.
    |
    */
    'models' => [
        'media' => Media::class,
        'file' => File::class,
        'pipeline_run' => PipelineRun::class,
        'pipeline_job' => PipelineJob::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Ids
    |--------------------------------------------------------------------------
    |
    | Media get a prefixed ULID as their public id (med_01JAB3…), which
    | `media://` references use.
    |
    */
    'ids' => [
        'media_prefix' => 'med',
    ],

    /*
    |--------------------------------------------------------------------------
    | Source
    |--------------------------------------------------------------------------
    |
    | The disk of config/filesystems.php where originals are stored by
    | default. A pipeline writes its renditions to the original's disk,
    | unless it sets its own `source`.
    |
    */
    'source' => env('MEDIATHEQUE_SOURCE', 'public'),

    /*
    |--------------------------------------------------------------------------
    | Paths
    |--------------------------------------------------------------------------
    |
    | `file_path_format` builds the path of originals, and names the files of
    | the ffmpeg driver. `run_path_format` builds the prefix of each pipeline
    | run: every transcoder writes the files of a run under it, so a run never
    | overwrites the files of another. Paths are recorded on the files.
    |
    | Placeholders: {media.<attribute>} (any attribute of your media model,
    | such as {media.uid} or {media.tenant_id}: a column's raw value, or an
    | accessor's when no column has that name), {type}, {handle}, {index}
    | ("-2" in a group, empty otherwise), {extension}, {run} and {date(Y/m)}.
    |
    */
    'file_path_format' => '{type}/{media.uid}/{handle}{index}.{extension}',

    'run_path_format' => '{type}/{media.uid}/{run}',

    /*
    |--------------------------------------------------------------------------
    | Ingest
    |--------------------------------------------------------------------------
    */
    'ingest' => [
        // `public`, or `private` for media served only through temporary URLs
        'visibility' => 'public',

        // The largest file ingest accepts, for types that don't set their
        // own `max_size`: bytes, or a string such as "500M" or "2G"
        'max_size' => '2G',

        'images' => [
            // Remove the location (EXIF GPS and XMP GPS properties) from
            // JPEG, PNG, WebP, TIFF, HEIF and AVIF images before they are
            // stored. The file is not re-encoded: its other metadata and its
            // pixels are kept
            'strip_location' => true,
        ],

        // Source::url($url): files downloaded from a URL, behind the SSRF
        // guard (docs/decisions/0032). The download connects only to public
        // addresses, checked after resolving the host and pinned for the
        // connection, and stops once the file is larger than `max_size` or
        // than the largest `max_size` of the types, whichever is smaller
        'downloads' => [
            // The hosts files may be downloaded from, with their subdomains,
            // such as ['cdn.example.com']; null for any public host. A list
            // passed to Source::url() replaces it for that call. Private
            // addresses are refused either way
            'hosts' => null,

            // Allow plain http URLs, besides https
            'allow_http' => false,

            // The redirects followed, each one checked like the first URL;
            // 0 to follow none
            'redirects' => 3,

            // Seconds the whole download may take, and its connection
            'timeout' => 120,
            'connect_timeout' => 10,

            // The largest file a URL import downloads: bytes, or a string
            // such as "500M" or "2G"; null to only apply the types' limits
            'max_size' => '1G',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Embeds
    |--------------------------------------------------------------------------
    |
    | Videos and audio on platforms, ingested with Source::embed($url): media
    | whose original is the platform's page, never downloaded at ingest
    | (docs/decisions/0029). `providers` lists the platforms whose pages can
    | be ingested; any other URL is rejected. A media gets the `video` or
    | `audio` type of its provider, and runs `pipeline` once probed (`embed`,
    | its poster from the provider's thumbnail, docs/decisions/0031), or none.
    | The local prober reads the providers' oEmbed, for `timeout` seconds at
    | most; Eclair's prober reads their APIs.
    |
    */
    'embeds' => [
        'providers' => ['youtube', 'vimeo', 'dailymotion', 'soundcloud', 'spotify', 'tiktok', 'instagram'],
        'pipeline' => 'embed',
        'timeout' => 5,

        // The pipeline that imports an embed's file (Mediatheque::importEmbed()),
        // with a rendition of `embed.download`, on a transcoder that runs it
        // (Eclair's). Null: embeds aren't imported.
        'import_pipeline' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Types
    |--------------------------------------------------------------------------
    |
    | A type is detected from the mime sniffed from the content: the first
    | type with a matching pattern wins, and a file that matches none is
    | rejected. Each type runs the pipeline of the same name by default, and
    | can set its own `max_size`. Set a type to false to remove it.
    |
    | Your config is merged with these defaults: a published config only
    | needs its overrides. Lists, such as `mimes`, replace the default list.
    |
    */
    'types' => [
        'video' => [
            'mimes' => ['video/*'],
            'max_size' => '10G',
        ],
        'audio' => [
            'mimes' => ['audio/*'],
            'max_size' => '1G',
        ],
        'image' => [
            'mimes' => ['image/*'],
            'max_size' => '50M',
        ],
        'document' => [
            'mimes' => ['application/pdf'],
            'max_size' => '200M',
        ],
        'font' => [
            'mimes' => ['font/*', 'application/font-*', 'application/x-font-*', 'application/vnd.ms-opentype'],
            'max_size' => '20M',
        ],
        'captions' => [
            'mimes' => ['text/vtt', 'application/x-subrip', 'text/srt'],
            'max_size' => '10M',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pipelines
    |--------------------------------------------------------------------------
    |
    | A pipeline is a set of renditions run by one transcoder. A rendition
    | has an operation (`op`) and its options, and can set `from`, `when`,
    | `keep`, `queue` and `role`. Rendition names start with a letter, then
    | letters, digits, "_" and "-", 64 characters at most.
    |
    | A pipeline's `renditions` replace the default renditions as a whole.
    | Set a pipeline to false to remove it.
    |
    */
    'pipelines' => [
        'video' => [
            'transcoder' => env('MEDIATHEQUE_TRANSCODER', 'ffmpeg'),
            'source' => null,
            'renditions' => [
                'h264' => ['op' => 'video.transcode', 'codec' => 'h264', 'max_width' => 1920],
                'poster' => ['op' => 'video.poster', 'role' => 'poster'],
                'thumbnails' => ['op' => 'video.thumbnails', 'count' => 5, 'role' => 'thumbnail'],
            ],
        ],
        'audio' => [
            'transcoder' => env('MEDIATHEQUE_TRANSCODER', 'ffmpeg'),
            'source' => null,
            'renditions' => [
                'mp3' => ['op' => 'audio.transcode', 'codec' => 'mp3'],
                'waveform' => ['op' => 'audio.waveform', 'role' => 'thumbnail'],
            ],
        ],
        // Other sizes and formats of images come from laravel-image, on the
        // fly. This pipeline only gives the HEIC, HEIF and AVIF images phones
        // take a JPEG every browser shows, played instead of the original,
        // which is kept. Other images run nothing, and are ready once probed
        'image' => [
            'transcoder' => 'ffmpeg',
            'source' => null,
            'renditions' => [
                'web' => [
                    'op' => 'image.convert',
                    'format' => 'jpeg',
                    'when' => ['mime' => ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence', 'image/avif']],
                ],
            ],
        ],
        // An embed's poster: its provider's thumbnail, downloaded from the
        // provider's thumbnail domains (`embed.thumbnail`), then a JPEG of
        // it stored with the media. The embed is ready once probed: its
        // poster follows (docs/decisions/0031)
        'embed' => [
            'transcoder' => env('MEDIATHEQUE_TRANSCODER', 'ffmpeg'),
            'source' => null,
            'renditions' => [
                'thumbnail' => ['op' => 'embed.thumbnail', 'keep' => false],
                'poster' => ['op' => 'image.convert', 'from' => 'thumbnail', 'format' => 'jpeg', 'role' => 'poster'],
            ],
        ],
        // An image of the first page of PDFs, rendered by Poppler
        // (`binaries.pdftoppm`). 1.x rendered every page: `count` takes a
        // number, or 'all'. The document is ready once probed: its thumbnail
        // follows
        'document' => [
            'transcoder' => env('MEDIATHEQUE_TRANSCODER', 'ffmpeg'),
            'source' => null,
            'renditions' => [
                'thumbnails' => [
                    'op' => 'document.thumbnails',
                    'count' => 1,
                    'role' => 'thumbnail',
                    'when' => ['mime' => ['application/pdf']],
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Transcoders
    |--------------------------------------------------------------------------
    |
    | Operations of the application's for the ffmpeg transcoder: a name a
    | rendition's `op` uses, and a class that implements
    | Folklore\Mediatheque\Transcoders\Ffmpeg\Operation. A name can't replace
    | a built-in operation; prefix yours (`app.bumper`). Other transcoders
    | don't run them (docs/decisions/0027).
    |
    */
    'transcoders' => [
        'ffmpeg' => [
            'operations' => [
                // 'app.bumper' => App\Media\Bumper::class,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Binaries
    |--------------------------------------------------------------------------
    |
    | The tools the local prober and the ffmpeg transcoder run: a name found
    | in the PATH, or an absolute path. `pdfinfo` and `pdftoppm` (Poppler,
    | optional) render the thumbnails of documents.
    |
    */
    'binaries' => [
        'ffmpeg' => env('MEDIATHEQUE_FFMPEG', 'ffmpeg'),
        'ffprobe' => env('MEDIATHEQUE_FFPROBE', 'ffprobe'),
        'pdfinfo' => env('MEDIATHEQUE_PDFINFO', 'pdfinfo'),
        'pdftoppm' => env('MEDIATHEQUE_PDFTOPPM', 'pdftoppm'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Probe
    |--------------------------------------------------------------------------
    |
    | The probe reads the technical metadata of each original, in a queued
    | job, before its pipeline starts. `timeout` is in seconds.
    |
    */
    'probe' => [
        'timeout' => 120,
    ],

    /*
    |--------------------------------------------------------------------------
    | Jobs
    |--------------------------------------------------------------------------
    |
    | The queue of the package's jobs: the probe, and the renditions of the
    | ffmpeg transcoder. `timeout` is in seconds: keep your queue's
    | `retry_after` longer than it.
    |
    */
    'jobs' => [
        'connection' => env('MEDIATHEQUE_QUEUE_CONNECTION'),
        'queue' => env('MEDIATHEQUE_QUEUE'),
        'tries' => 3,
        'timeout' => 3600,
    ],

    /*
    |--------------------------------------------------------------------------
    | URLs
    |--------------------------------------------------------------------------
    |
    | Private media only get temporary URLs, valid for this many seconds.
    |
    */
    'urls' => [
        'temporary_ttl' => 3600,

        // Signers of CDNs that sign their own URLs, by disk: a class that
        // implements Folklore\Mediatheque\Contracts\UrlSigner, resolved from
        // the container. The temporary URLs of the disk's files are then its
        // `url` (the CDN) signed by it, instead of the disk's own signature
        'signers' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Prune
    |--------------------------------------------------------------------------
    |
    | What `mediatheque:prune`, which the application schedules, deletes:
    | media soft-deleted more than `after_days` ago, with their stored files,
    | and ended runs older than `runs_after_days`, keeping each media's last
    | run of each pipeline. Keep runs longer than a remote transcoder retries
    | its webhooks for. Null leaves them.
    |
    */
    'prune' => [
        'after_days' => 30,
        'runs_after_days' => 7,
    ],

    /*
    |--------------------------------------------------------------------------
    | Events
    |--------------------------------------------------------------------------
    |
    | `RenditionProgressed` is dispatched each time a rendition's progress
    | passes a multiple of `progress_step`, between 0 and 1: every 5 % by
    | default. The package doesn't broadcast it.
    |
    */
    'events' => [
        'progress_step' => 0.05,
    ],

    /*
    |--------------------------------------------------------------------------
    | Monitoring
    |--------------------------------------------------------------------------
    |
    | What the Monitoring read model and `mediatheque:status` report. A run
    | still running after `stuck_after` seconds is stuck. Durations are
    | computed over at most `max_rows` renditions of the period.
    |
    */
    'monitoring' => [
        'stuck_after' => 3600,
        'max_rows' => 10000,
    ],
];
