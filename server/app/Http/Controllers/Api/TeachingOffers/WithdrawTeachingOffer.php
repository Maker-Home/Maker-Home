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
 * Withdraw an offer to teach (docs/design.md EVT-18): its instructor withdraws their own from their list of
 * offers, and it ends as withdrawn. One ended already is answered as it stands.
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
     * @param  WithdrawTeachingOfferRequest  $request  Nothing more.
     * @param  TeachingOfferRecord  $teachingOfferId  The offer the path names.
     * @return TeachingOffer|Refusal A refusal with code `notFound` for another person's offer.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function __invoke(WithdrawTeachingOfferRequest $request, TeachingOfferRecord $teachingOfferId): TeachingOffer|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = ($signedIn === null ? null : $this->people->find($signedIn->value))
            ?? throw new \LogicException('events.teachingOffer.mine.delete is for a person: the permission step refuses a call without one.');
        $withdrawn = $this->offers->withdraw($teachingOfferId, $by);

        return $withdrawn instanceof Refusal ? $withdrawn : $this->answers->of([$withdrawn])[0];
    }
}
