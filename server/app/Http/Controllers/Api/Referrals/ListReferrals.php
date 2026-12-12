<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Referrals;

use App\Contracts\People\PersonRepository;
use App\Http\Requests\Referrals\ListReferralsRequest;
use App\Http\Resources\Referrals\Referral;
use App\Services\Referrals\ReferralResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List every referral (docs/design.md REF-4), the newest first: the admin's memberships page draws them, each
 * with who referred whom, the day the new member joined, where it stands now, why one earned nothing and the
 * reward one gave. Kept to one member's referrals, to one new member's, or to some statuses, where asked. A
 * person is named only to a caller signed in or an integration key.
 */
final readonly class ListReferrals
{
    /**
     * @param  ReferralResources  $resources  The referrals, paged.
     * @param  PersonRepository  $people  The people the filters name.
     */
    public function __construct(
        private ReferralResources $resources,
        private PersonRepository $people,
    ) {}

    /**
     * One page of the referrals.
     *
     * @param  ListReferralsRequest  $request  The filters and the page.
     * @return Page<Referral>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListReferralsRequest $request): Page|Refusal
    {
        $keys = [];
        foreach (['referrer' => $request->referrerId(), 'referred' => $request->referredId()] as $filter => $id) {
            if ($id === null) {
                $keys[$filter] = null;

                continue;
            }
            $person = $this->people->find($id);
            if ($person === null) {
                return Page::empty($request->page());
            }
            $keys[$filter] = $person->id;
        }

        return $this->resources->page($keys['referrer'], $keys['referred'], $request->statuses(), $request->page(), Caller::of($request));
    }
}
