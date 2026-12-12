<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Affiliations;

use App\Http\Requests\People\EndAffiliationRequest;
use App\Http\Resources\People\Affiliation;
use App\Models\People\Affiliation as AffiliationRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\People\Affiliations;
use App\Services\People\PersonAffiliationsInclude;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * End an affiliation for a lower price early, with a reason (docs/design.md MEM-23): the person no longer holds
 * the affiliation. From today its holder's lower price no longer applies, and a purchase kept at it is
 * priced again before it is paid. An integration key given the permission ends one, which names the key.
 */
final readonly class EndAffiliation
{
    /**
     * @param  Affiliations  $affiliations  Ends it.
     * @param  PersonAffiliationsInclude  $answers  Gives the affiliation as the list does.
     * @param  ActedByCaller  $actors  Who ends it: the person signed in, or an integration key.
     */
    public function __construct(
        private Affiliations $affiliations,
        private PersonAffiliationsInclude $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * End it.
     *
     * @param  EndAffiliationRequest  $request  Why.
     * @param  Person  $personId  The person the path named.
     * @param  AffiliationRecord  $affiliationId  The affiliation the path named, of that person.
     * @return Affiliation|Refusal A refusal with code `alreadyEnded` for an affiliation ended already or expired.
     */
    public function __invoke(EndAffiliationRequest $request, Person $personId, AffiliationRecord $affiliationId): Affiliation|Refusal
    {
        $endedBy = $this->actors->signedIn(Caller::of($request));
        if ($endedBy === null) {
            return StandardRefusals::noCredential();
        }
        $ended = $this->affiliations->end($affiliationId, $request->reason(), $endedBy);
        if ($ended instanceof Refusal) {
            return $ended;
        }

        return $this->answers->getResources($personId, [$ended])[0];
    }
}
