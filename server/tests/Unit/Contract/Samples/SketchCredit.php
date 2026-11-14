<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Support\Contract\MayBeLeftOut;

/**
 * Who worked on a sketch: a resource that is not a person's, holding people's records in each of the
 * three ways a field can hold one.
 */
final readonly class SketchCredit
{
    /**
     * @param  string  $title  The sketch's title.
     * @param  SketchOwner  $drawer  Who drew it.
     * @param  ?SketchOwner  $reviewer  Who looked it over, if anyone did.
     * @param  ?SketchOwner  $helper  Who helped; left out when nobody did.
     */
    public function __construct(
        public string $title,
        public SketchOwner $drawer,
        public ?SketchOwner $reviewer,
        #[MayBeLeftOut] public ?SketchOwner $helper,
    ) {}
}
