<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Referrals;

use App\Http\Resources\People\Person as PersonResource;
use App\Models\People\Person;
use App\Services\People\PersonViews;
use App\Services\Referrals\ReferralCodes;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Make or read a person's referral code (REF-1, SEC-10): it makes the person's code where they have none, and answers the one they have
 * otherwise. It answers the person as their read gives it, whose `referralCode` holds the code and the link to
 * the join page that carries it. A repeat makes nothing and answers the same
 * code, so it takes no version tag and no idempotency key. The code is random and tells nothing of the
 * person. A member in good standing or grace gets their own; a role or an integration key that carries the
 * permission gets anyone's. Another person's id is answered as one that names nobody.
 */
final readonly class SetReferralCode
{
    /**
     * @param  ReferralCodes  $codes  Makes or finds the code.
     * @param  PersonViews  $views  The answer, as the person's read gives it.
     */
    public function __construct(private ReferralCodes $codes, private PersonViews $views) {}

    /**
     * The person's code.
     *
     * @param  Request  $request  The request, which carries nothing.
     * @param  Person  $personId  The person the path names.
     * @return PersonResource|Refusal A refusal with code `referralsOff` while referrals are not offered.
     */
    public function __invoke(Request $request, Person $personId): PersonResource|Refusal
    {
        $code = $this->codes->give($personId);
        if ($code instanceof Refusal) {
            return $code;
        }

        return PersonResource::of($this->views->of($personId, Caller::of($request)));
    }
}
