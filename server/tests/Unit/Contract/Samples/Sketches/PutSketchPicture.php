<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Sketches;

use Tests\Unit\Contract\Samples\SketchPictureRequest;

/**
 * Put a sketch's picture. Its bytes are the body; the answer has none.
 */
final readonly class PutSketchPicture
{
    /**
     * Nothing to say.
     *
     * @param  SketchPictureRequest  $request  The picture.
     * @param  string  $sketchId  The sketch.
     */
    public function __invoke(SketchPictureRequest $request, string $sketchId): null
    {
        return null;
    }
}
