<?php

namespace Folklore\Mediatheque\Tests\Feature\Transcoders;

use Folklore\Mediatheque\Contracts\Mediatheque as MediathequeContract;
use Folklore\Mediatheque\Contracts\Models\File;
use Folklore\Mediatheque\Contracts\Transcoder;
use Folklore\Mediatheque\Enums\JobStatus;
use Folklore\Mediatheque\Enums\MediaStatus;
use Folklore\Mediatheque\Enums\PipelineStatus;
use Folklore\Mediatheque\Enums\TranscoderErrorCode;
use Folklore\Mediatheque\Enums\Visibility;
use Folklore\Mediatheque\Events\MediaFailed;
use Folklore\Mediatheque\Events\MediaReady;
use Folklore\Mediatheque\Events\PipelineCompleted;
use Folklore\Mediatheque\Events\RenditionCompleted;
use Folklore\Mediatheque\Events\RenditionProgressed;
use Folklore\Mediatheque\Exceptions\InvalidPipeline;
use Folklore\Mediatheque\Facades\Mediatheque;
use Folklore\Mediatheque\Jobs\RunRendition;
use Folklore\Mediatheque\Models\Media;
use Folklore\Mediatheque\Models\PipelineRun;
use Folklore\Mediatheque\Pipelines\Rendition;
use Folklore\Mediatheque\Support\LocalFiles;
use Folklore\Mediatheque\Tests\DatabaseTestCase;
use Folklore\Mediatheque\Tests\Support\SecondOutputMissingOperation;
use Folklore\Mediatheque\Tests\Support\TrimOperation;
use Folklore\Mediatheque\Transcoders\Ffmpeg\FfmpegTranscoder;
use Folklore\Mediatheque\Transcoders\Ffmpeg\OperationContext;
use Folklore\Mediatheque\Transcoders\TranscoderManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * The whole flow on fixtures, with the sync queue: ingest, probe, pipeline,
 * renditions. One test per operation of the driver.
 */
class FfmpegTranscoderTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->requiresBinary('ffmpeg');
        $this->requiresBinary('ffprobe');
        Storage::fake('public');
    }

    private function ingest(string $fixture, string $name, ?Visibility $visibility = null, ?string $pipeline = null): Media
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        copy(self::fixturePath($fixture), $path);

        $media = Mediatheque::ingest(new UploadedFile($path, $name, null, null, true), visibility: $visibility, pipeline: $pipeline);
        $this->assertInstanceOf(Media::class, $media);

        return Media::query()->with('mediaFiles')->findOrFail($media->id);
    }

    /**
     * What ffprobe reads from a stored file.
     *
     * @return array<array-key, mixed>
     */
    private function ffprobe(File $file): array
    {
        $process = new Process(['ffprobe', '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', Storage::disk('public')->path((string) $file->path())]);
        $process->mustRun();

        $output = json_decode($process->getOutput(), true);
        $this->assertIsArray($output);

        return $output;
    }

    #[Test]
    public function the_package_registers_the_ffmpeg_transcoder(): void
    {
        $driver = app(TranscoderManager::class)->driver('ffmpeg');

        $this->assertInstanceOf(FfmpegTranscoder::class, $driver);
        $this->assertInstanceOf(Transcoder::class, $driver);
        $this->assertTrue($driver->supports('video.transcode'));
        $this->assertFalse($driver->supports('video.hls'));
    }

    #[Test]
    public function an_uploaded_video_is_transcoded_and_ready_to_play(): void
    {
        Event::fake([MediaReady::class, PipelineCompleted::class, RenditionCompleted::class]);
        $before = glob(LocalFiles::root().'/*') ?: [];

        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $this->assertSame(MediaStatus::Ready, $media->status());
        $run = PipelineRun::query()->where('name', '!=', 'probe')->sole();
        $this->assertSame(PipelineStatus::Completed, $run->status());
        $this->assertSame(['h264', 'poster', 'thumbnails'], array_keys($run->renditions()));

        $h264 = $media->file('h264');
        $this->assertNotNull($h264);
        $this->assertStringStartsWith($run->pathPrefix().'/', (string) $h264->path());
        $this->assertSame(['video/mp4', 320, 180], [$h264->mime(), $h264->width(), $h264->height()]);
        $this->assertSame(hash('sha256', (string) Storage::disk('public')->get((string) $h264->path())), $h264->checksum());
        $this->assertNotNull($h264->duration());
        $probe = $this->ffprobe($h264);
        $this->assertSame('h264', data_get($probe, 'streams.0.codec_name'));
        $this->assertSame($media->url(), $h264->url(), 'The media plays its main rendition.');

        $poster = $media->file('poster');
        $this->assertSame(['image/jpeg', 'poster', 320, 180], [$poster?->mime(), $poster?->role(), $poster?->width(), $poster?->height()]);
        $this->assertSame($poster?->path(), $media->thumbnail()?->path());
        $this->assertIsString($poster?->metadata('thumbhash'), 'A poster has its placeholder.');

        $thumbnails = $media->files('thumbnails');
        $this->assertSame([0, 1, 2, 3, 4], $thumbnails->map(fn (File $file) => $file->index())->all());
        $this->assertSame(['thumbnail'], $thumbnails->map(fn (File $file) => $file->role())->unique()->values()->all());
        foreach ($thumbnails as $thumbnail) {
            Storage::disk('public')->assertExists((string) $thumbnail->path());
        }

        Event::assertDispatchedTimes(MediaReady::class, 1);
        Event::assertDispatchedTimes(PipelineCompleted::class, 2);
        Event::assertDispatched(PipelineCompleted::class, fn (PipelineCompleted $event) => $event->run->name() === 'probe');
        Event::assertDispatchedTimes(RenditionCompleted::class, 4);
        $this->assertSame($before, glob(LocalFiles::root().'/*') ?: [], 'No temporary file is left.');
    }

    #[Test]
    public function a_vertical_video_is_turned_upright_and_fitted(): void
    {
        config(['mediatheque.pipelines.video.renditions' => [
            'h264' => ['op' => 'video.transcode', 'codec' => 'h264', 'max_width' => 360, 'preset' => 'ultrafast'],
        ]]);

        $media = $this->ingest('media/test_vertical_hevc.mp4', 'portrait.mp4');

        $h264 = $media->file('h264');
        $this->assertSame([360, 640], [$h264?->width(), $h264?->height()]);
        $this->assertSame(MediaStatus::Ready, $media->status());
    }

    #[Test]
    public function h264_is_written_for_the_web(): void
    {
        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $h264 = $media->file('h264');
        $this->assertNotNull($h264);
        $this->assertSame(['encoded', 'encoded'], [$h264->metadata('video'), $h264->metadata('audio')]);
        $probe = $this->ffprobe($h264);
        $this->assertSame(['High', 'yuv420p'], [data_get($probe, 'streams.0.profile'), data_get($probe, 'streams.0.pix_fmt')]);
        $this->assertTrue($this->startsFast($h264), 'The index comes before the data (faststart).');
        preg_match('/x264 - core .*? - options: (.*?)\x00/', (string) Storage::disk('public')->get((string) $h264->path()), $match);
        $settings = [];
        foreach (explode(' ', $match[1] ?? '') as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            $settings[$key] = $value;
        }
        // The fixture has 30 frames per second; 320 × 180 is capped at 1000 kbit/s.
        $this->assertEquals(
            ['crf' => '23.0', 'keyint' => '120', 'vbv_maxrate' => '1000', 'vbv_bufsize' => '2000', 'subme' => '7'],
            array_intersect_key($settings, array_flip(['crf', 'keyint', 'vbv_maxrate', 'vbv_bufsize', 'subme'])),
            'The medium preset at CRF 23, a keyframe every 4 seconds and a maximum bitrate.',
        );
    }

    #[Test]
    public function passthrough_copies_a_video_that_already_fits(): void
    {
        config(['mediatheque.pipelines.video.renditions' => [
            'h264' => ['op' => 'video.transcode', 'max_width' => 1920, 'max_height' => 1920, 'passthrough' => true],
        ]]);

        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $h264 = $media->file('h264');
        $this->assertNotNull($h264);
        $this->assertSame(['copied', 'copied'], [$h264->metadata('video'), $h264->metadata('audio')]);
        $this->assertSame(
            $this->streamHashes(self::fixturePath('media/test.mp4')),
            $this->streamHashes(Storage::disk('public')->path((string) $h264->path())),
            'The packets of both streams are the same.',
        );
        $this->assertSame([320, 180], [$h264->width(), $h264->height()]);
        $this->assertTrue($this->startsFast($h264));
    }

    #[Test]
    public function passthrough_encodes_a_video_that_does_not_fit(): void
    {
        config(['mediatheque.pipelines.video.renditions' => [
            'hevc' => ['op' => 'video.transcode', 'max_width' => 360, 'passthrough' => true, 'preset' => 'ultrafast', 'role' => 'other'],
            'smaller' => ['op' => 'video.transcode', 'max_width' => 160, 'passthrough' => true, 'preset' => 'ultrafast', 'role' => 'other'],
            'bitrate' => ['op' => 'video.transcode', 'max_bitrate' => 20, 'passthrough' => true, 'preset' => 'ultrafast', 'role' => 'other'],
        ]]);

        $hevc = $this->ingest('media/test_vertical_hevc.mp4', 'portrait.mp4');
        $this->assertSame('encoded', $hevc->file('hevc')?->metadata('video'));
        $this->assertSame('h264', data_get($this->ffprobe($hevc->file('hevc')), 'streams.0.codec_name'));

        $media = $this->ingest('media/test.mp4', 'clip.mp4');
        $this->assertSame([160, 90, 'encoded'], [$media->file('smaller')?->width(), $media->file('smaller')?->height(), $media->file('smaller')?->metadata('video')]);
        $this->assertSame('encoded', $media->file('bitrate')?->metadata('video'), 'The video is above `max_bitrate`.');
    }

    #[Test]
    public function a_transcode_keeps_the_span_of_start_and_duration(): void
    {
        config(['mediatheque.pipelines.video.renditions' => [
            'h264' => ['op' => 'video.transcode', 'start' => 2, 'duration' => 3, 'preset' => 'ultrafast'],
        ]]);

        $media = $this->ingest('media/test_vertical_hevc.mp4', 'portrait.mp4');

        $h264 = $media->file('h264');
        $this->assertNotNull($h264);
        $this->assertSame('encoded', $h264->metadata('video'));
        $this->assertEqualsWithDelta(3.0, $h264->duration(), 0.1);
        $duration = data_get($this->ffprobe($h264), 'format.duration');
        $this->assertIsNumeric($duration);
        $this->assertEqualsWithDelta(3.0, (float) $duration, 0.1);
    }

    #[Test]
    public function passthrough_copies_the_first_seconds_of_a_video_that_already_fits(): void
    {
        config(['mediatheque.pipelines.video.renditions' => [
            'preview' => ['op' => 'video.transcode', 'max_width' => 1280, 'max_height' => 1280, 'passthrough' => true, 'duration' => 0.5],
        ]]);

        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $preview = $media->file('preview');
        $this->assertNotNull($preview);
        $this->assertSame(['copied', 'copied'], [$preview->metadata('video'), $preview->metadata('audio')]);
        // Copied packets end on their own boundaries: the last audio frame can run over.
        $this->assertEqualsWithDelta(0.5, $preview->duration(), 0.1);
        $this->assertTrue($this->startsFast($preview));
    }

    #[Test]
    public function a_transcode_that_starts_after_the_end_fails(): void
    {
        config(['mediatheque.pipelines.video.renditions' => [
            'h264' => ['op' => 'video.transcode', 'start' => 30],
        ]]);

        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $job = PipelineRun::query()->where('name', 'video')->sole()->job('h264');
        $this->assertSame(JobStatus::Failed, $job?->status());
        $this->assertSame(TranscoderErrorCode::UnsupportedInput, $job->error()?->code);
        $this->assertNull($media->file('h264'));
    }

    #[Test]
    public function a_transcode_refuses_a_span_that_is_not_in_seconds(): void
    {
        config(['mediatheque.pipelines.video.renditions' => [
            'h264' => ['op' => 'video.transcode', 'duration' => '15s'],
        ]]);

        $this->ingest('media/test.mp4', 'clip.mp4');

        $job = PipelineRun::query()->where('name', 'video')->sole()->job('h264');
        $this->assertSame(TranscoderErrorCode::OperationFailed, $job?->error()?->code);
        $this->assertStringContainsString('"duration"', (string) $job->error()->message);
    }

    /**
     * The hash of each stream's packets, which a copy keeps.
     */
    private function streamHashes(string $path): string
    {
        $process = new Process(['ffmpeg', '-v', 'error', '-i', $path, '-map', '0', '-c', 'copy', '-f', 'streamhash', '-hash', 'md5', '-']);
        $process->mustRun();

        return $process->getOutput();
    }

    /**
     * Whether a stored MP4 has its index (`moov`) before its data (`mdat`).
     */
    private function startsFast(File $file): bool
    {
        $head = substr((string) Storage::disk('public')->get((string) $file->path()), 0, 4096);
        $moov = strpos($head, 'moov');
        $mdat = strpos($head, 'mdat');

        return $moov !== false && ($mdat === false || $moov < $mdat);
    }

    #[Test]
    public function a_private_media_has_private_renditions(): void
    {
        $media = $this->ingest('media/test.mp4', 'clip.mp4', Visibility::Private);

        foreach ($media->files() as $file) {
            $this->assertSame('private', Storage::disk('public')->getVisibility((string) $file->path()), $file->handle());
        }
    }

    #[Test]
    public function audio_is_transcoded_to_mp3_with_a_waveform(): void
    {
        $media = $this->ingest('media/test.wav', 'song.wav');

        $this->assertSame(MediaStatus::Ready, $media->status());
        $mp3 = $media->file('mp3');
        $this->assertNotNull($mp3);
        $this->assertSame('audio/mpeg', $mp3->mime());
        $this->assertSame('mp3', data_get($this->ffprobe($mp3), 'streams.0.codec_name'));
        $this->assertSame(['image/png', 1200, 240], [$media->file('waveform')?->mime(), $media->file('waveform')?->width(), $media->file('waveform')?->height()]);
        $this->assertSame('waveform', $media->thumbnail()?->handle());
    }

    #[Test]
    public function a_rendition_reads_from_another_one_of_the_same_run(): void
    {
        config(['mediatheque.pipelines.video.renditions' => [
            'small' => ['op' => 'video.transcode', 'max_width' => 160, 'preset' => 'ultrafast', 'keep' => false],
            'h264' => ['op' => 'video.transcode', 'max_width' => 1920, 'preset' => 'ultrafast', 'from' => 'small'],
            'poster' => ['op' => 'video.poster', 'role' => 'poster', 'from' => 'h264'],
        ]]);

        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $this->assertNull($media->file('small'), 'A rendition that is not kept has no file.');
        $this->assertSame([160, 90], [$media->file('h264')?->width(), $media->file('h264')?->height()], 'It read from the small one.');
        $this->assertSame(160, $media->file('poster')?->width());
        $this->assertSame(MediaStatus::Ready, $media->status());
    }

    #[Test]
    public function a_failed_main_rendition_fails_the_media_and_the_renditions_that_read_from_it(): void
    {
        Event::fake([MediaFailed::class]);
        config(['mediatheque.pipelines.video.renditions' => [
            'h264' => ['op' => 'video.transcode', 'codec' => 'theora'],
            'poster' => ['op' => 'video.poster', 'role' => 'poster', 'from' => 'h264'],
            'thumbnails' => ['op' => 'video.thumbnails', 'count' => 2, 'role' => 'thumbnail'],
        ]]);

        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $run = PipelineRun::query()->where('name', '!=', 'probe')->sole();
        $this->assertSame(MediaStatus::Failed, $media->status());
        $this->assertSame(PipelineStatus::Failed, $run->status());
        $this->assertSame(TranscoderErrorCode::DependencyFailed, $run->job('poster')?->error()?->code);
        $this->assertSame(JobStatus::Completed, $run->job('thumbnails')?->status(), 'Independent renditions continue.');
        Event::assertDispatched(MediaFailed::class, fn (MediaFailed $event) => $event->error?->code === TranscoderErrorCode::OperationFailed);
    }

    #[Test]
    public function a_rendition_whose_condition_does_not_match_is_skipped(): void
    {
        config(['mediatheque.pipelines.video.renditions' => [
            'h264' => ['op' => 'video.transcode', 'preset' => 'ultrafast'],
            'long' => ['op' => 'video.poster', 'role' => 'poster', 'when' => ['min_duration' => 60]],
        ]]);

        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $run = PipelineRun::query()->where('name', '!=', 'probe')->sole();
        $this->assertSame(JobStatus::Skipped, $run->job('long')?->status());
        $this->assertSame(PipelineStatus::Completed, $run->status());
        $this->assertSame(MediaStatus::Ready, $media->status());
    }

    #[Test]
    public function a_retried_job_of_an_ended_rendition_changes_nothing(): void
    {
        $media = $this->ingest('media/test.mp4', 'clip.mp4');
        $run = PipelineRun::query()->where('name', '!=', 'probe')->sole();
        $files = $media->files()->map(fn (File $file) => $file->path())->all();

        app()->call([new RunRendition($run->id, 'h264'), 'handle']);

        $this->assertSame($files, Media::query()->findOrFail($media->id)->files()->map(fn (File $file) => $file->path())->all());
        $this->assertSame(1, $run->job('h264')?->attempts());
    }

    #[Test]
    public function running_the_pipeline_again_only_produces_what_changed(): void
    {
        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $mediatheque = app(MediathequeContract::class);
        $this->assertNull($mediatheque->runPipeline($media));

        config(['mediatheque.pipelines.video.renditions.poster' => ['op' => 'video.poster', 'role' => 'poster', 'time' => 0.5]]);
        $rerun = $mediatheque->runPipeline($media);

        $this->assertNotNull($rerun);
        $this->assertSame(['poster'], array_keys($rerun->renditions()));
        $this->assertSame(PipelineStatus::Completed, PipelineRun::query()->where('uid', $rerun->key())->sole()->status());
        $this->assertStringStartsWith($rerun->pathPrefix().'/', (string) Media::query()->findOrFail($media->id)->file('poster')?->path());
    }

    #[Test]
    public function an_ingest_can_choose_its_pipeline(): void
    {
        config(['mediatheque.pipelines.clip' => ['renditions' => [
            'poster' => ['op' => 'video.poster', 'role' => 'poster'],
        ]]]);

        $media = $this->ingest('media/test.mp4', 'clip.mp4', pipeline: 'clip');

        $this->assertSame('clip', PipelineRun::query()->where('name', '!=', 'probe')->sole()->name());
        $this->assertNotNull($media->file('poster'));
        $this->assertSame(MediaStatus::Ready, $media->status(), 'A pipeline without a main rendition makes the media ready once probed.');
    }

    /**
     * What a transcode of the fixture reports to its progress callback.
     *
     * @param  array<string, mixed>  $metadata
     * @return list<float>
     */
    private function transcodeReports(array $metadata): array
    {
        $reports = [];
        $directory = app(LocalFiles::class)->temporaryDirectory();

        try {
            app(FfmpegTranscoder::class)->operation('video.transcode')->run(new OperationContext(
                input: self::fixturePath('media/test.mp4'),
                outputDirectory: $directory,
                rendition: Rendition::fromArray('h264', ['op' => 'video.transcode', 'preset' => 'ultrafast']),
                metadata: $metadata,
                progress: function (float $progress) use (&$reports) {
                    $reports[] = $progress;
                },
                timeout: 60,
            ));
        } finally {
            LocalFiles::removeDirectory($directory);
        }

        return $reports;
    }

    #[Test]
    public function a_transcode_reports_its_progress_only_when_the_input_duration_is_known(): void
    {
        $this->assertSame([], $this->transcodeReports([]), 'Without a duration, ffmpeg measures nothing: the rendition\'s progress stays null until it ends.');
        $this->assertNotSame([], $this->transcodeReports(['duration' => 1.0]));
    }

    #[Test]
    public function a_transcode_of_a_span_measures_its_progress_on_the_span(): void
    {
        $reports = [];
        $directory = app(LocalFiles::class)->temporaryDirectory();

        try {
            app(FfmpegTranscoder::class)->operation('video.transcode')->run(new OperationContext(
                input: self::fixturePath('media/test_vertical_hevc.mp4'),
                outputDirectory: $directory,
                rendition: Rendition::fromArray('preview', ['op' => 'video.transcode', 'duration' => 4, 'preset' => 'ultrafast']),
                metadata: ['duration' => 22.1],
                progress: function (float $progress) use (&$reports) {
                    $reports[] = $progress;
                },
                timeout: 60,
            ));
        } finally {
            LocalFiles::removeDirectory($directory);
        }

        $this->assertNotEmpty($reports);
        $this->assertGreaterThan(0.5, max(0.0, ...$reports), 'On the 4 seconds of the span, not the input\'s 22.');
    }

    #[Test]
    public function a_transcode_dispatches_its_progress(): void
    {
        Event::fake([RenditionProgressed::class]);

        $this->ingest('media/test.mp4', 'clip.mp4');

        Event::assertDispatched(RenditionProgressed::class, fn (RenditionProgressed $event) => $event->rendition() === 'h264' && $event->progress > 0 && $event->progress < 1);
    }

    #[Test]
    public function the_outputs_a_failed_rendition_wrote_are_deleted_with_the_media(): void
    {
        config([
            'mediatheque.transcoders.ffmpeg.operations' => ['app.pair' => SecondOutputMissingOperation::class],
            'mediatheque.pipelines.pairs' => ['renditions' => ['pair' => ['op' => 'app.pair', 'role' => 'edit']]],
        ]);
        $media = $this->ingest('media/image.jpg', 'photo.jpg');

        try {
            Mediatheque::runPipeline($media, 'pairs');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('1.jpg', $exception->getMessage());
        }

        $run = PipelineRun::query()->where('name', 'pairs')->sole();
        $this->assertSame(PipelineStatus::Failed, $run->status());
        $this->assertCount(1, Storage::disk('public')->allFiles($run->pathPrefix()), 'The first output was written, and not recorded.');
        $this->assertNull($media->fresh()?->file('pair'));

        $media->forceDelete();

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    private function withTrimOperation(): void
    {
        config([
            'mediatheque.transcoders.ffmpeg.operations' => ['app.trim' => TrimOperation::class],
            'mediatheque.pipelines.edits' => ['renditions' => [
                'trim' => ['op' => 'app.trim', 'role' => 'edit', 'duration' => 10],
            ]],
        ]);
    }

    #[Test]
    public function the_driver_supports_the_operations_of_the_application(): void
    {
        $driver = app(FfmpegTranscoder::class);
        $this->assertFalse($driver->supports('app.trim'));

        $this->withTrimOperation();

        $this->assertTrue($driver->supports('app.trim'));
        $this->assertTrue($driver->supports('video.transcode'));
        $this->assertInstanceOf(TrimOperation::class, $driver->operation('app.trim'));
        $this->assertSame([...FfmpegTranscoder::OPERATIONS, 'app.trim' => TrimOperation::class], $driver->operations());
    }

    #[Test]
    public function an_operation_of_the_application_runs_with_the_options_of_a_run(): void
    {
        $this->withTrimOperation();
        $media = $this->ingest('media/test.mp4', 'clip.mp4');
        $before = glob(LocalFiles::root().'/*') ?: [];

        $run = Mediatheque::runPipeline($media, 'edits', options: ['trim' => ['start' => 0.2, 'duration' => 0.5]]);

        $this->assertInstanceOf(PipelineRun::class, $run);
        $run = PipelineRun::query()->with('pipelineJobs')->findOrFail($run->id);
        $this->assertSame(PipelineStatus::Completed, $run->status());
        $this->assertSame(['trim' => ['start' => 0.2, 'duration' => 0.5]], $run->runOptions());

        $media = Media::query()->with('mediaFiles')->findOrFail($media->id);
        $trim = $media->file('trim');
        $this->assertNotNull($trim);
        $this->assertSame(['video/mp4', 'edit'], [$trim->mime(), $trim->role()]);
        $this->assertStringStartsWith($run->pathPrefix().'/', (string) $trim->path());
        $this->assertEqualsWithDelta(0.5, (float) Arr::string($this->ffprobe($trim), 'format.duration'), 0.1, 'The run\'s duration replaced the config\'s.');
        $this->assertSame(MediaStatus::Ready, $media->status());
        $this->assertSame($before, glob(LocalFiles::root().'/*') ?: [], 'The temporary files are removed.');

        $this->assertNull(Mediatheque::runPipeline($media, 'edits', options: ['trim' => ['start' => 0.2, 'duration' => 0.5]]), 'The same options again produce nothing.');
    }

    #[Test]
    public function an_operation_of_the_application_that_fails_its_requirements_fails_its_rendition(): void
    {
        $this->withTrimOperation();
        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $run = Mediatheque::runPipeline($media, 'edits', options: ['trim' => ['duration' => -1]]);

        $this->assertInstanceOf(PipelineRun::class, $run);
        $run = PipelineRun::query()->with('pipelineJobs')->findOrFail($run->id);
        $this->assertSame(PipelineStatus::Failed, $run->status());
        $this->assertSame(TranscoderErrorCode::OperationFailed, $run->job('trim')?->error()?->code);
        $media = Media::query()->with('mediaFiles')->findOrFail($media->id);
        $this->assertNull($media->file('trim'));
        $this->assertSame(MediaStatus::Ready, $media->status(), 'A rendition whose role is not main doesn\'t fail the media.');
    }

    #[Test]
    public function a_rendition_whose_operation_is_not_registered_is_refused(): void
    {
        config(['mediatheque.pipelines.edits' => ['renditions' => ['trim' => ['op' => 'app.trim']]]]);
        $media = $this->ingest('media/test.mp4', 'clip.mp4');

        $this->expectException(InvalidPipeline::class);
        $this->expectExceptionMessage('doesn\'t support the operation "app.trim"');

        Mediatheque::runPipeline($media, 'edits');
    }
}
