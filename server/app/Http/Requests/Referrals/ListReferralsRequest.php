<?php

declare(strict_types=1);

namespace App\Http\Requests\Referrals;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing every referral (docs/design.md REF-4): only one member's, only one new member's and
 * only those standing some ways now, each where asked, and the page.
 */
#[Describes('Only the referrals this member made. An id that names nobody lists nothing.', field: 'referrerId')]
#[Describes('Only the referral of this person. An id that names nobody lists nothing.', field: 'referredId')]
#[Describes('Only referrals that stand one of these ways now, by their values with a comma between, as `pending,rewarded`. Left out for every referral. A page kept to some may hold fewer than asked, and its cursor reads on.', field: 'status')]
#[Filter('referrerId', reads: 'referrer')]
#[Filter('referredId', reads: 'referred')]
#[Filter('status')]
final class ListReferralsRequest extends ApiRequest
{
    use PagedRequest;
    use ReferralStatuses;

    /** How a person's id is written. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'referrerId' => ['sometimes', 'string', self::ID_PATTERN],
            'referredId' => ['sometimes', 'string', self::ID_PATTERN],
            ...$this->statusRules(),
            ...$this->pageRules(),
        ];
    }

    /**
     * The member asked for, by public id; null for every member.
     */
    public function referrerId(): ?string
    {
        $id = $this->validated('referrerId');

        return is_string($id) ? $id : null;
    }

    /**
     * The person referred asked for, by public id; null for every person.
     */
    public function referredId(): ?string
    {
        $id = $this->validated('referredId');

        return is_string($id) ? $id : null;
    }
}
