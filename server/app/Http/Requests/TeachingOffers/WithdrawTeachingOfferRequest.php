<?php

declare(strict_types=1);

namespace App\Http\Requests\TeachingOffers;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;

/**
 * The input of withdrawing an offer to teach (docs/design.md EVT-18): an admin's reason for declining
 * another person's offer, which that person is told.
 */
#[Describes('Why an admin declines another person\'s offer, which the instructor is told. Needed from an admin, and refused from the instructor who offered.', field: 'reason')]
final class WithdrawTeachingOfferRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'string', 'min:1', 'max:'.EventFields::REASON_MAX],
        ];
    }

    /**
     * The reason; null where none was sent.
     */
    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
