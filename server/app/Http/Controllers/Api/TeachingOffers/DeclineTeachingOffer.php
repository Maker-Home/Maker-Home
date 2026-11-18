<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TeachingOffers;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\TeachingOffers\DeclineTeachingOfferRequest;
use App\Http\Resources\TeachingOffers\TeachingOffer;
use App\Models\TeachingOffers\TeachingOffer as TeachingOfferRecord;
use App\Services\TeachingOffers\TeachingOfferAnswers;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Decline an offer to teach (docs/design.md EVT-18): an admin who decides offers declines one from the
 * admins' list with a reason, and the instructor is told why. It is decided by a person.
 */
final readonly class DeclineTeachingOffer
{
    /**
     * @param  TeachingOffers  $offers  Declines it.
     * @param  TeachingOfferAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who declines it.
     */
    public function __construct(
        private TeachingOffers $offers,
        private TeachingOfferAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Decline it.
     *
     * @param  DeclineTeachingOfferRequest  $request  Why.
     * @param  TeachingOfferRecord  $teachingOfferId  The offer the path names.
     * @return TeachingOffer|Refusal A refusal with code `offerEnded` for an offer ended already.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function __invoke(DeclineTeachingOfferRequest $request, TeachingOfferRecord $teachingOfferId): TeachingOffer|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = ($signedIn === null ? null : $this->people->find($signedIn->value))
            ?? throw new \LogicException('events.teachingOffer.decide is for a person: the permission step refuses a call without one.');
        $declined = $this->offers->decline($teachingOfferId, $by, $request->reason());

        return $declined instanceof Refusal ? $declined : $this->answers->of([$declined])[0];
    }
}
