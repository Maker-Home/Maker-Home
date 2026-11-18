<?php

declare(strict_types=1);

namespace App\Http\Requests\EventChangeRequests;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;

/**
 * The input of approving a request to move or cancel a class (docs/design.md EVT-11, EVT-25): whether a
 * move to a time its area is held is made all the same, and what everyone registered is told.
 */
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Describes('Why the class moves or is canceled, as everyone registered is told and as the calendar shows it. Left out, the reason the instructor gave is used. The request keeps the instructor\'s words as they were.', field: 'reason')]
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
        return [
            ...EventFields::doubleBookingRules(),
            'reason' => ['sometimes', 'string', 'min:1', 'max:'.EventFields::REASON_MAX],
        ];
    }

    /**
     * What everyone registered is told; null for the reason the instructor gave.
     */
    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }

    /**
     * Whether a double booking is made.
     */
    public function allowDoubleBooking(): bool
    {
        return EventFields::allowDoubleBooking($this);
    }
}
