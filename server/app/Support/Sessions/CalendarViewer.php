<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\SessionPriceFor;
use App\Support\Refusal;

/**
 * Who reads the calendar on one call, as the permission function answered once for it (docs/design.md
 * EVT-2, R402; decision 13 of the plan): a member, who sees the sessions for members whole and pays a
 * member's price, or anyone else, who is given them in the short form, which read by its id carries the
 * words of the refusal that names the members, and is refused with that refusal on registering.
 */
final readonly class CalendarViewer
{
    /**
     * @param  ?Refusal  $excluded  Null for a member; for anyone else, the refusal with code
     *                              `audienceExcludes`, whose words say who a session for members is for.
     */
    public function __construct(public ?Refusal $excluded) {}

    /**
     * Whether the caller is a member, in good standing or in grace.
     */
    public function isMember(): bool
    {
        return $this->excluded === null;
    }

    /**
     * Which price the caller would pay today.
     */
    public function priceFor(): SessionPriceFor
    {
        return $this->isMember() ? SessionPriceFor::Member : SessionPriceFor::Nonmember;
    }
}
