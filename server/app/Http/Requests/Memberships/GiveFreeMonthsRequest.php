<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Services\Memberships\FreeMonthService;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of giving a membership free months (docs/design.md PAY-73): how many, and why, in words written
 * for the member.
 */
#[Describes('How many free months to give, from 1 to 12. Each covers one renewal of the membership.', field: 'months')]
#[Describes('Why, written for the member, who sees it on their invoice. Up to 500 characters.', field: 'reason')]
#[Example(['months' => 2, 'reason' => 'Thank you for running the open house.'])]
final class GiveFreeMonthsRequest extends ApiRequest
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
            'months' => ['required', 'integer:strict', 'min:1', 'max:'.FreeMonthService::MOST_MONTHS],
            'reason' => ['required', 'string', 'min:1', 'max:'.FreeMonthService::MOST_REASON],
        ];
    }

    /**
     * How many months.
     */
    public function months(): int
    {
        return (int) $this->validated('months');
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
