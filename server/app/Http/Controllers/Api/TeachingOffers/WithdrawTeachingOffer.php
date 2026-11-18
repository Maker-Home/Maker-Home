<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TeachingOffers;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\TeachingOffers\WithdrawTeachingOfferRequest;
use App\Http\Resources\TeachingOffers\TeachingOffer;
use App\Models\TeachingOffers\TeachingOffer as TeachingOfferRecord;
use App\Services\TeachingOffers\TeachingOfferAnswers;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Withdraw an offer to teach (docs/design.md EVT-18): its instructor withdraws it from their list of
 * offers, and it ends as withdrawn; an admin who runs events declines it from the admins' list with a
 * reason, and the instructor is told why. One ended already is answered as it stands.
 */
final readonly class WithdrawTeachingOffer
{
    /**
     * @param  TeachingOffers  $offers  Withdraws it.
     * @param  TeachingOfferAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who withdraws it.
     */
    public function __construct(
        private TeachingOffers $offers,
        private TeachingOfferAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  WithdrawTeachingOfferRequest  $request  An admin's reason.
     * @param  TeachingOfferRecord  $teachingOfferId  The offer the path names.
     * @return TeachingOffer|Refusal A refusal with code `malformed` for an admin who gives no reason, or an
     *                               instructor who gives one for their own offer.
     */
    public function __invoke(WithdrawTeachingOfferRequest $request, TeachingOfferRecord $teachingOfferId): TeachingOffer|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        $withdrawn = $this->offers->withdraw($teachingOfferId, $by, $request->reason());

        return $withdrawn instanceof Refusal ? $withdrawn : $this->answers->of([$withdrawn])[0];
    }
}
