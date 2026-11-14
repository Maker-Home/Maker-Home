<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

/**
 * One cell of a report's row, or one total (docs/design.md REP-3).
 */
final readonly class ReportCell
{
    /**
     * @param  string  $column  The key of its column.
     * @param  string|int|bool|null  $value  Its value, as its column's type writes it; null for empty,
     *                                       and for a person's field the caller does not see.
     */
    public function __construct(
        public string $column,
        public string|int|bool|null $value,
    ) {}
}
