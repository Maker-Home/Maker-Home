<?php

declare(strict_types=1);

namespace App\Support\Imports;

/**
 * One line of a run's comparison with its source (docs/design.md MIG-3, MIG-6): what is counted, the
 * figure at the source and the figure here.
 */
final readonly class ImportComparisonLine
{
    /**
     * @param  string  $measure  What is counted.
     * @param  int  $source  The figure at the source.
     * @param  int  $here  The figure here.
     */
    public function __construct(
        public string $measure,
        public int $source,
        public int $here,
    ) {}
}
