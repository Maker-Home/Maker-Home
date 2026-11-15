<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventPriceFor;
use App\Support\Refusal;

/**
 * Who reads the calendar on one call, as the permission function answered once for it (docs/design.md
 * EVT-2; decision 13 of the plan): a member, who sees the events for members and pays a member's price, or
 * anyone else, who is answered the refusal that names the members wherever an event for members is asked
 * for by its id.
 */
final readonly class CalendarViewer
{
    /**
     * @param  ?Refusal  $excluded  Null for a member; for anyone else, the refusal with code
     *                              `audienceExcludes` that an event for members is answered with.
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
    public function priceFor(): EventPriceFor
    {
        return $this->isMember() ? EventPriceFor::Member : EventPriceFor::Nonmember;
    }
}
