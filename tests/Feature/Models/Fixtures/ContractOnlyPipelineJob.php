<?php

namespace Folklore\Mediatheque\Tests\Feature\Models\Fixtures;

use Carbon\CarbonInterface;
use Folklore\Mediatheque\Contracts\Models\PipelineJob;
use Folklore\Mediatheque\Contracts\Models\PipelineRun;
use Folklore\Mediatheque\Enums\JobStatus;
use Folklore\Mediatheque\Pipelines\Rendition;
use Folklore\Mediatheque\Transcoders\TranscoderError;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * An Eloquent model that implements the contract of a pipeline job without
 * extending the package's model, which 2.0 refuses: package code reads the
 * package model's relations, columns and internal methods.
 */
class ContractOnlyPipelineJob extends Model implements PipelineJob
{
    public function run(): PipelineRun
    {
        throw new LogicException('Never read.');
    }

    public function rendition(): Rendition
    {
        throw new LogicException('Never read.');
    }

    public function status(): JobStatus
    {
        return JobStatus::Queued;
    }

    public function progress(): ?float
    {
        return null;
    }

    public function attempts(): int
    {
        return 0;
    }

    public function error(): ?TranscoderError
    {
        return null;
    }

    public function reason(): ?string
    {
        return null;
    }

    public function queuedAt(): ?CarbonInterface
    {
        return null;
    }

    public function startedAt(): ?CarbonInterface
    {
        return null;
    }

    public function endedAt(): ?CarbonInterface
    {
        return null;
    }
}
