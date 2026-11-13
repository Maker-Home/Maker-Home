<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Models\Imports\ImportComparisonRow as ImportComparisonRowRecord;

/**
 * One line of a run's comparison, as the API gives it (docs/design.md MIG-3, MIG-6).
 */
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
     *
     * @param  ImportComparisonRowRecord  $row  The line.
     */
    public static function of(ImportComparisonRowRecord $row): self
    {
        return new self($row->measure, $row->source_figure, $row->here_figure);
    }
}
