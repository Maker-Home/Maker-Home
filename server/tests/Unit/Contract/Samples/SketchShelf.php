<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Support\Contract\ReadAlone;

/**
 * A shelf of sketches: a resource that is not a person's, with a field that its read gives and a row of a
 * list leaves out.
 */
final readonly class SketchShelf
{
    /**
     * @param  string  $title  The shelf's title.
     * @param  ?array<mixed>  $tags  Null in PHP where it was not read, as in a row.
     */
    public function __construct(
        public string $title,
        /** @var list<string> The tags on the shelf now, which its read alone gives. */
        #[ReadAlone] public ?array $tags,
    ) {}
}
