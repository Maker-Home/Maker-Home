<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Models\Memberships\MembershipPeriod;

/**
 * A membership's paid first term whose days wait for a course (docs/design.md MEM-24): the span its payment
 * recorded from the first day of cover with no last day and no correction, the course the plan names now,
 * if it still names one, and the day the term starts at the latest, the first day of cover plus the limit on
 * the first term's start as the setting stands now, where one is set. Worked out when asked and stored nowhere.
 */
final readonly class WaitingFirstTerm
{
    /**
     * @param  int  $membershipKey  The membership's row key.
     * @param  MembershipPeriod  $period  The open span its payment recorded.
     * @param  ?int  $courseKey  The row key of the course the plan names now; null where it names none.
     * @param  ?string  $startsBy  The day the term starts at the latest, `Y-m-d`; null where the setting sets no limit, so it waits for the course alone.
     */
    public function __construct(
        public int $membershipKey,
        public MembershipPeriod $period,
        public ?int $courseKey,
        public ?string $startsBy,
    ) {}

    /**
     * The first day of cover, `Y-m-d`.
     */
    public function coverStartsOn(): string
    {
        return $this->period->starts_on;
    }
}
