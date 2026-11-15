<?php

declare(strict_types=1);

namespace App\Enums\Reports;

/**
 * What a column of a report holds (docs/design.md REP-1, REP-3): how each of its cells is written.
 */
enum ReportColumnType: string
{
    /** Text, as written. */
    case Text = 'text';

    /** A whole number, such as a count. */
    case Integer = 'integer';

    /** A day, written `Y-m-d` in the organization's time zone. */
    case Date = 'date';

    /** Yes or no. */
    case Boolean = 'boolean';

    /**
     * An amount of money: a cell's value is a whole count of minor units, and its `currency` the ISO 4217
     * code. Each currency is totaled apart, by the report from the ledger's reader, never by adding cells.
     */
    case Money = 'money';
}
