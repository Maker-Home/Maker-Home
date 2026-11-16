<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

/**
 * What the input of the memberships operations shares: what a public id, a currency code and a day are,
 * how many people a plan covers at most, and what a plan's description is.
 */
final class PlanFields
{
    /** A public id. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /** An ISO 4217 currency code. */
    public const string CURRENCY_PATTERN = 'regex:/^[A-Z]{3}$/';

    /** A day, in ISO 8601. */
    public const string DAY_FORMAT = 'date_format:Y-m-d';

    /** The most people one plan covers. */
    public const int MOST_PEOPLE_COVERED = 50;

    /** The longest description of a plan. */
    public const int DESCRIPTION_MAX = 2000;

    /** A plan's description: plain text whose only control characters are a tab and a line's end. */
    public const string DESCRIPTION_PATTERN = 'regex:/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/';
}
