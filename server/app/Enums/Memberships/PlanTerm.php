<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * How long one paid term of a plan is (docs/design.md MEM-3).
 */
enum PlanTerm: string
{
    /** A term of one month. */
    case Monthly = 'monthly';

    /** A term of one year. */
    case Yearly = 'yearly';

    /**
     * The word for one term, as a sentence says it: "month" or "year".
     */
    public function word(): string
    {
        return match ($this) {
            self::Monthly => 'month',
            self::Yearly => 'year',
        };
    }
}
