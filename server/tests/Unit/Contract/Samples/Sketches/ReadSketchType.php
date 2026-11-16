<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Sketches;

use Tests\Unit\Contract\Samples\SketchTag;

/**
 * Read what a type of sketch is called. A path parameter that is not an id.
 */
final readonly class ReadSketchType
{
    /**
     * A fixed tag.
     */
    public function __invoke(): SketchTag
    {
        return new SketchTag('draft', 1);
    }
}
