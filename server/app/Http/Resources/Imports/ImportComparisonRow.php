<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Support\Contract\Example;
use App\Support\Imports\ImportComparisonLine;

/**
 * One line of a run's comparison, as the API gives it (MIG-3, MIG-6).
 */
#[Example(['measure' => 'Members on Individual in good standing', 'source' => 212, 'here' => 212])]
final readonly class ImportComparisonRow
{
    /**
     * @param  string  $measure  What is counted or totaled, such as the members on one plan with one standing.
     * @param  int  $source  The figure at the import source. Money is in minor units.
     * @param  int  $here  The figure in the member system.
     */
    public function __construct(
        public string $measure,
        public int $source,
        public int $here,
    ) {}

    /**
     * The answer for a line as stored.
     */
    public static function of(ImportComparisonLine $row): self
    {
        return new self($row->measure, $row->source, $row->here);
    }
}
