<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\SuspensionRepository;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Reinstate a suspended person (docs/design.md MEM-10): every suspension that holds is lifted, and
 * standing returns to whatever the recorded facts give, since it is derived. Reinstating a person who is
 * not suspended changes nothing. The person is answered as their read now gives them, with their new tag
 * (API-26). An integration key given the permission reinstates a person, and each
 * suspension it lifts records the key (API-22). Until the migration that keeps the key has run, a key is
 * refused as unavailable.
 */
final readonly class ReinstatePerson
{
    /**
     * @param  SuspensionRepository  $suspensions  Lifts the suspension.
     * @param  ActedByCaller  $actors  Who lifts it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a suspension keeps the key yet.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private SuspensionRepository $suspensions,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private PersonViews $views,
    ) {}

    /**
     * Lift it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal The person, reinstated; a refusal with code `unavailable` for a key while the update
     *                        that keeps it has not run.
     */
    public function __invoke(Request $request, PersonRecord $personId): Person|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'reinstate people', ['suspensions.lifted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $this->suspensions->reinstate($personId, $by);

        return Person::of($this->views->of($personId, Caller::of($request)));
    }
}
