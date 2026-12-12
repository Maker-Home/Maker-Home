<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TeachingOffers;

use App\Contracts\People\PersonRepository;
use App\Http\Requests\TeachingOffers\WithdrawTeachingOfferRequest;
use App\Http\Resources\TeachingOffers\TeachingOffer;
use App\Models\TeachingOffers\TeachingOffer as TeachingOfferRecord;
use App\Services\Permissions\RecordPermissions;
use App\Services\TeachingOffers\TeachingOfferResources;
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
     * @param  TeachingOfferResources  $resources  The answer.
     * @param  PersonRepository  $people  Who withdraws it.
     * @param  RecordPermissions  $records  Refuses another person's offer as one that does not exist.
     */
    public function __construct(
        private TeachingOffers $offers,
        private TeachingOfferResources $resources,
        private PersonRepository $people,
        private RecordPermissions $records,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  WithdrawTeachingOfferRequest  $request  Nothing more.
     * @param  TeachingOfferRecord  $teachingOfferId  The offer the path names.
     * @return TeachingOffer|Refusal A refusal with code `permissionMissing` for another person's offer, as for
     *                               an id of none.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function __invoke(WithdrawTeachingOfferRequest $request, TeachingOfferRecord $teachingOfferId): TeachingOffer|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = ($signedIn === null ? null : $this->people->find($signedIn->value))
            ?? throw new \LogicException('events.teachingOffer.mine.delete is for a person: the permission step refuses a call without one.');
        if ($teachingOfferId->person_id !== $by->id) {
            return $this->records->asMissing($request, 'teachingOfferId');
        }

        return $this->resources->of([$this->offers->withdraw($teachingOfferId, $by)])[0];
    }
}
