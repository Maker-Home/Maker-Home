<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\ReadAlone;

/**
 * A shelf that says one field is both always there and read alone, which no field can be.
 */
final readonly class SketchAlwaysShelf
{
    /**
     * @param  list<string>  $tags  The tags on the shelf now.
     */
    public function __construct(
        #[AlwaysPresent] #[ReadAlone] public array $tags,
    ) {}
}
