<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\SessionPriceFor;
use App\Support\Refusal;

/**
 * Who reads the calendar on one call, as the permission function answered once for it (docs/design.md
 * EVT-2): a member, who pays a member's price, or anyone else, who pays a nonmember's and is refused a
 * session for members with the refusal that names the members.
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
