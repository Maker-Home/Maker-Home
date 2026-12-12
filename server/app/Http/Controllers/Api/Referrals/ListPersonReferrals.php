<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Referrals;

use App\Http\Requests\Referrals\ListPersonReferralsRequest;
use App\Http\Resources\Referrals\Referral;
use App\Models\People\Person;
use App\Services\Referrals\ReferralResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the referrals a person made (docs/design.md REF-4, SEC-10), the newest first: the member's portal
 * draws them on its referrals page, each with who joined, the day they joined and where it stands now. Why
 * one earned nothing, the day one qualifies and the reward one gave are given only to a caller who lists
 * every membership. A member in good standing
 * or grace lists their own; a role or an integration key that carries the permission lists anyone's. Another
 * person's id is answered as one that names nobody.
 */
final readonly class ListPersonReferrals
{
    /**
     * @param  ReferralResources  $resources  The referrals, paged.
     */
    public function __construct(private ReferralResources $resources) {}

    /**
     * One page of the person's referrals.
     *
     * @param  ListPersonReferralsRequest  $request  The filter and the page.
     * @param  Person  $personId  The person the path names.
     * @return Page<Referral>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPersonReferralsRequest $request, Person $personId): Page|Refusal
    {
        return $this->resources->page($personId->id, null, $request->statuses(), $request->page(), Caller::of($request));
    }
}
