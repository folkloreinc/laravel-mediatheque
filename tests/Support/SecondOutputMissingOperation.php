<?php

namespace Folklore\Mediatheque\Tests\Support;

use Folklore\Mediatheque\Pipelines\Rendition;
use Folklore\Mediatheque\Transcoders\Ffmpeg\LocalOutput;
use Folklore\Mediatheque\Transcoders\Ffmpeg\Operation;
use Folklore\Mediatheque\Transcoders\Ffmpeg\OperationContext;

/**
 * An operation of two outputs whose second can't be read once the first is
 * stored: the rendition fails after writing its first output.
 */
class SecondOutputMissingOperation implements Operation
{
    public function extension(Rendition $rendition): string
    {
        return 'jpg';
    }

    public function run(OperationContext $context): array
    {
        copy($context->input, $context->outputDirectory.'/0.jpg');

        return [
            new LocalOutput($context->outputDirectory.'/0.jpg', 'image/jpeg', 0),
            new LocalOutput($context->outputDirectory.'/1.jpg', 'image/jpeg', 1),
        ];
    }
}
