<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Support\Contract\Example;

/**
 * One cell of a report's row, or one total (REP-3).
 *
 * A cell of a money column is an amount in minor units with the ISO 4217 code of its currency; a money
 * column's totals are one cell for each currency.
 */
#[Example(['column' => 'members', 'value' => 212, 'currency' => null])]
final readonly class ReportCell
{
    /**
     * @param  string  $column  The key of its column.
     * @param  string|int|bool|null  $value  Its value, as its column's type writes it; null for empty,
     *                                       and for a person's field the caller does not see. For a
     *                                       money column, a count of minor units.
     * @param  ?string  $currency  For a money column's cell or total that is not empty, the ISO 4217 code
     *                             of its currency; null for any other.
     */
    public function __construct(
        public string $column,
        public string|int|bool|null $value,
        public ?string $currency = null,
    ) {}
}
