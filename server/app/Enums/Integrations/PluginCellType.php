<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * The type of a column of a table on a plugin's page (INT-6): which field of each of its cells is filled.
 */
enum PluginCellType: string
{
    /** Plain text, in `text`. */
    case Text = 'text';

    /** A number, in `number`. */
    case Number = 'number';

    /** An amount of money, in `money`: minor units and a currency code. */
    case Money = 'money';

    /** A moment, in `at`, which a screen shows in the organization's time zone. */
    case Moment = 'moment';

    /** Yes or no, in `boolean`. */
    case Boolean = 'boolean';

    /** How a thing stands, in `text`, with how it reads in `tone`. */
    case Status = 'status';

    /** A record of the system's, in `recordType` with `person` for a person and `reference` for any other, which a screen draws as a link to its page. */
    case Reference = 'reference';
}
