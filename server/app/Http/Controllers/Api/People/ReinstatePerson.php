<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\Suspensions;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Reinstate a suspended person (docs/design.md MEM-10): every suspension that holds is lifted, and
 * standing returns to whatever the recorded facts give, since it is derived. Reinstating a person who is
 * not suspended changes nothing. An integration key given the permission reinstates a person, and each
 * suspension it lifts records the key (API-22). Until the migration that keeps the key has run, a key is
 * refused as unavailable.
 */
final readonly class ReinstatePerson
{
    /**
     * @param  Suspensions  $suspensions  Lifts the suspension.
     * @param  ActedByCaller  $actors  Who lifts it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a suspension keeps the key yet.
     */
    public function __construct(
        private Suspensions $suspensions,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Lift it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  Person  $personId  The person the path named.
     * @return ?Refusal A refusal with code `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(Request $request, Person $personId): ?Refusal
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

        return null;
    }
}
