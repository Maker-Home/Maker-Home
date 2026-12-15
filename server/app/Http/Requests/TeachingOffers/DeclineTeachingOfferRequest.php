<?php

declare(strict_types=1);

namespace App\Http\Requests\TeachingOffers;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of declining an offer to teach (docs/design.md EVT-18): why, which the instructor is told.
 */
#[Describes('Why it is declined, as the instructor who offered reads it.', field: 'reason')]
#[Example(['reason' => 'Another instructor is teaching it this term.'])]
final class DeclineTeachingOfferRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:'.SessionFields::REASON_MAX]];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
