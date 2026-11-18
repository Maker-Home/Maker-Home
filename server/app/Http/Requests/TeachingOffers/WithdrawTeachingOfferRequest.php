<?php

declare(strict_types=1);

namespace App\Http\Requests\TeachingOffers;

use App\Http\Requests\ApiRequest;

/**
 * The input of withdrawing one's own offer to teach (docs/design.md EVT-18): none, so a field sent is
 * refused.
 */
final class WithdrawTeachingOfferRequest extends ApiRequest
{
    /**
     * No field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [];
    }
}
