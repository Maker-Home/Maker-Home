<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Sketches;

use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Tests\Unit\Contract\Samples\SketchAnswer;
use Tests\Unit\Contract\Samples\SketchKind;

/**
 * Read one sketch (docs/design.md API-1). Its path names a record.
 */
final readonly class ReadSketch
{
    /**
     * A fixed sketch.
     */
    public function __invoke(): SketchAnswer
    {
        return new SketchAnswer(PublicId::fromBits(str_repeat("\x01", 17)), 'Title', null, SketchKind::Draft, CarbonImmutable::now(), CarbonImmutable::now()->toDateString(), [], [], null, 0, 1.0, false, null, [], [], null, null);
    }
}
