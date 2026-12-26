<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Support\Contract\Example;

/**
 * A tag on a sketch: a resource class nested in another.
 */
#[Example(['label' => 'Pencil', 'weight' => 2])]
final readonly class SketchTag
{
    /**
     * @param  string  $label  What the tag says.
     * @param  int  $weight  How much it counts.
     */
    public function __construct(
        public string $label,
        public int $weight,
    ) {}
}
