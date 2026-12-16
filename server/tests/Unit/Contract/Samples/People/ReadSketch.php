<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\People;

use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Tests\Unit\Contract\Samples\SketchResource;
use Tests\Unit\Contract\Samples\SketchType;

/**
 * Read one sketch (docs/design.md API-1): the one its path names. Its path names a record, as
 * {@see SketchResource} says.
 *
 * A sketch nobody may see is not found ({@see SampleSketches}).
 */
final readonly class ReadSketch
{
    /**
     * A fixed sketch.
     */
    public function __invoke(): SketchResource
    {
        return new SketchResource(PublicId::fromBytes(str_repeat("\x01", 17)), 'Title', null, SketchType::Draft, CarbonImmutable::now(), CarbonImmutable::now()->toDateString(), [], [], null, 0, 1.0, false, null, [], [], null, null);
    }
}
