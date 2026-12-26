<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Support\Contract\AtMost;

/**
 * A resource that states a cap on a field that is no list, which stops the generator.
 */
final readonly class SketchCappedTitle
{
    /**
     * @param  string  $title  The title.
     */
    public function __construct(
        #[AtMost(3)] public string $title,
    ) {}
}
