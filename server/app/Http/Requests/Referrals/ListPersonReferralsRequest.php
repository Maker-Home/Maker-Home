<?php

declare(strict_types=1);

namespace App\Http\Requests\Referrals;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the referrals a person made (docs/design.md REF-4): only those standing some ways
 * now, where asked, and the page.
 */
#[Describes('Only referrals that stand one of these ways now, by their values with a comma between, as `pending,rewarded`. Left out for every referral. A page kept to some may hold fewer than asked, and its cursor reads on.', field: 'status')]
#[Filter('status')]
final class ListPersonReferralsRequest extends ApiRequest
{
    use PagedRequest;
    use ReferralStatuses;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->statusRules(), ...$this->pageRules()];
    }
}
