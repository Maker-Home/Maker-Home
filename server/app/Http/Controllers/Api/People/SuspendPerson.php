<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\SuspensionRepository;
use App\Http\Requests\People\SuspendPersonRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Suspend a person, at once and with a reason (docs/design.md MEM-10, SEC-21, API-15, API-18). It is
 * separate from payment. A suspended person's tokens are refused from that moment, and the
 * `membership.suspended` hook it announces is how the sign-in part ends every sign-in session and
 * personal token of theirs. An integration key given the permission suspends a person, and the suspension
 * records the key as who suspended them (API-22). Until the migration that keeps the key has run, a key is
 * refused as unavailable.
 */
final readonly class SuspendPerson
{
    /**
     * @param  SuspensionRepository  $suspensions  Suspends.
     * @param  ActedByCaller  $actors  Who suspends: the caller's person, or an integration key.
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
     * Suspend them.
     *
     * @param  SuspendPersonRequest  $request  Why.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal The person, suspended; a refusal: `unavailable` for a key while the update
     *                        that keeps it has not run, or what the suspension service gives.
     */
    public function __invoke(SuspendPersonRequest $request, PersonRecord $personId): Person|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'suspend people', ['suspensions.suspended_by_integration_key_id', 'suspensions.lifted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $suspension = $this->suspensions->suspend($personId, $request->reason(), $by);
        if ($suspension instanceof Refusal) {
            return $suspension;
        }

        return Person::of($this->views->of($personId, Caller::of($request)));
    }
}
