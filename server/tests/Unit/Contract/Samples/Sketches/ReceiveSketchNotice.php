<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Sketches;

use Tests\Unit\Contract\Samples\SketchNoticeRequest;

/**
 * Take a notice from outside. Public, with an opaque body.
 */
final readonly class ReceiveSketchNotice
{
    /**
     * Taken.
     *
     * @param  SketchNoticeRequest  $request  The notice.
     */
    public function __invoke(SketchNoticeRequest $request): null
    {
        return null;
    }
}
