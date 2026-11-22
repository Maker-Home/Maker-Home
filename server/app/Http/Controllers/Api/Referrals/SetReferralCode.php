<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Referrals;

use App\Http\Resources\Referrals\ReferralCode;
use App\Models\People\Person;
use App\Services\Referrals\ReferralCodes;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Get a person's referral code (docs/design.md REF-1, SEC-10): the member's portal calls it when the member
 * presses to get their link. It makes the person's code where they have none, and answers the one they have
 * otherwise, with the link to the join page that carries it. A repeat makes nothing and answers the same
 * code, so it takes no version tag and no idempotency key. The code is random and tells nothing of the
 * person. A member in good standing or grace gets their own; a role or an integration key that carries the
 * permission gets anyone's. Another person's id is answered as one that names nobody.
 */
final readonly class SetReferralCode
{
    /**
     * @param  ReferralCodes  $codes  Makes or finds the code.
     */
    public function __construct(private ReferralCodes $codes) {}

    /**
     * The person's code.
     *
     * @param  Request  $request  The request, which carries nothing.
     * @param  Person  $personId  The person the path names.
     * @return ReferralCode|Refusal A refusal with code `referralsOff` while referrals are not offered.
     */
    public function __invoke(Request $request, Person $personId): ReferralCode|Refusal
    {
        $code = $this->codes->give($personId);
        if ($code instanceof Refusal) {
            return $code;
        }

        return new ReferralCode($code->code, $this->codes->linkOf($code->code));
    }
}
