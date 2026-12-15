<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TeachingOffers;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\TeachingOffers\AcceptTeachingOfferRequest;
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
 * Accept an offer to teach (docs/design.md EVT-18, W-51 step 4): an admin who manages events accepts an
 * offer from the admins' list. For a session, the instructor is put on it; for a program, a draft session of the
 * program is made at the start chosen, with the instructor on it, which the admin then publishes. The
 * instructor is told. The answer names the session. It is decided by a caller who also holds what making
 * the session or naming its instructor itself asks. An integration key given the permissions accepts one,
 * and the offer records the key as who ended it (API-22); until the migration that keeps it has run, a key
 * is refused as unavailable.
 */
final readonly class AcceptTeachingOffer
{
    /**
     * @param  TeachingOffers  $offers  Accepts it.
     * @param  TeachingOfferResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who accepts it: the caller's person, or an integration key.
     * @param  Authorizer  $permissions  Whether the caller may manage events itself.
     * @param  KeyColumns  $keyColumns  Whether the offer keeps the key yet.
     */
    public function __construct(
        private TeachingOffers $offers,
        private TeachingOfferResources $resources,
        private ActedByCaller $actors,
        private Authorizer $permissions,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Accept it.
     *
     * @param  AcceptTeachingOfferRequest  $request  For an offer for a program, the class to make.
     * @param  TeachingOfferRecord  $teachingOfferId  The offer the path names.
     * @return TeachingOffer|Refusal A refusal: `permissionMissing` for a caller who may not manage events;
     *                               `offerEnded` for an offer ended already; `invalidArgument` for an
     *                               offer for a program with no start, a field sent for an offer for a class,
     *                               or a class with no end and no length to take it from;
     *                               `unknownReference` for an area not offered; `areaClash` for a start
     *                               at a time the area is held, unless a double booking is allowed;
     *                               `notProgramInstructor` for an instructor taken off the program's list
     *                               since; `sessionCanceled` for a class canceled since; `unavailable`
     *                               for a key while the update that keeps it has not run.
     */
    public function __invoke(AcceptTeachingOfferRequest $request, TeachingOfferRecord $teachingOfferId): TeachingOffer|Refusal
    {
        $caller = Caller::of($request);
        $manages = $this->permissions->checkOperation($caller, Permission::EventsSessionCreate);
        if ($manages instanceof Refusal) {
            return $manages;
        }
        $by = $this->actors->signedIn($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'accept offers to teach', ['teaching_offers.ended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $accepted = $this->offers->accept($teachingOfferId, $by, $request->acceptance());

        return $accepted instanceof Refusal ? $accepted : $this->resources->of([$accepted])[0];
    }
}
