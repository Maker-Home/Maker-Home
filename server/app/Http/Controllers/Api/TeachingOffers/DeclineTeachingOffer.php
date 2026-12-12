<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TeachingOffers;

use App\Http\Requests\TeachingOffers\DeclineTeachingOfferRequest;
use App\Http\Resources\TeachingOffers\TeachingOffer;
use App\Models\TeachingOffers\TeachingOffer as TeachingOfferRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\TeachingOffers\TeachingOfferResources;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Decline an offer to teach (docs/design.md EVT-18): an admin who decides offers declines one from the
 * admins' list with a reason, and the instructor is told why. An integration key given the permission
 * declines one, and the offer records the key as who ended it (API-22); until the migration that keeps it
 * has run, a key is refused as unavailable.
 */
final readonly class DeclineTeachingOffer
{
    /**
     * @param  TeachingOffers  $offers  Declines it.
     * @param  TeachingOfferResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who declines it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the offer keeps the key yet.
     */
    public function __construct(
        private TeachingOffers $offers,
        private TeachingOfferResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Decline it.
     *
     * @param  DeclineTeachingOfferRequest  $request  Why.
     * @param  TeachingOfferRecord  $teachingOfferId  The offer the path names.
     * @return TeachingOffer|Refusal A refusal: `offerEnded` for an offer ended already; `unavailable`
     *                               for a key while the update that keeps it has not run.
     */
    public function __invoke(DeclineTeachingOfferRequest $request, TeachingOfferRecord $teachingOfferId): TeachingOffer|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'decline offers to teach', ['teaching_offers.ended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $declined = $this->offers->decline($teachingOfferId, $by, $request->reason());

        return $declined instanceof Refusal ? $declined : $this->resources->of([$declined])[0];
    }
}
