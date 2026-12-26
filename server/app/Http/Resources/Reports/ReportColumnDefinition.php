<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Support\Contract\Example;

/**
 * One column of a report (REP-3, REP-7).
 */
#[Example(['key' => 'members', 'title' => 'Members', 'type' => 'integer', 'visibility' => null, 'totaled' => true])]
final readonly class ReportColumnDefinition
{
    /**
     * @param  string  $key  Its key, as a cell's `column` names it.
     * @param  string  $title  Its heading.
     * @param  ReportColumnType  $type  What each cell holds.
     * @param  ?VisibilityClass  $visibility  The class of a person's field it shows: a cell is empty for a
     *                                        person on whom the caller does not see that class. Null for
     *                                        a column that shows nothing of a person.
     * @param  bool  $totaled  Whether it is added up.
     */
    public function __construct(
        public string $key,
        public string $title,
        public ReportColumnType $type,
        public ?VisibilityClass $visibility,
        public bool $totaled,
    ) {}
}
