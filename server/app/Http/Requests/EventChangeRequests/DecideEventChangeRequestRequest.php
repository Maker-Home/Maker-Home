<?php

declare(strict_types=1);

namespace App\Http\Requests\EventChangeRequests;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;

/**
 * The input of approving a request to move or cancel a class (docs/design.md EVT-11, EVT-25): whether a
 * move to a time its area is held is made all the same.
 */
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
final class DecideEventChangeRequestRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return EventFields::doubleBookingRules();
    }

    /**
     * Whether a double booking is made.
     */
    public function allowDoubleBooking(): bool
    {
        return EventFields::allowDoubleBooking($this);
    }
}
