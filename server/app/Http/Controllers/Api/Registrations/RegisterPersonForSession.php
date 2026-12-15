<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Registrations\RegisterPersonForSessionRequest;
use App\Http\Resources\Registrations\RegistrationsMade;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\PersonReads;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\Registrations;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;

/**
 * Register a person for a session, as an admin (docs/design.md EVT-3), with a reason kept on the
 * registration: at no charge, which confirms it at once, or with an invoice raised to the person for the
 * seat and the materials, left for them to pay, which confirms it once paid. Nobody's saved method is
 * charged. The checks of registering are the same as a person's own, in the same order; whether the person
 * has signed what the session asks holds it back in nothing, as for a person's own (AGR-5). It is refused without an
 * `Idempotency-Key` (API-4).
 *
 * An integration key given the permission registers a person as an admin does, and the registration
 * records the key as who registered it (API-22). A key sent beside a person's token registers as that
 * person. Until the migration that keeps the key has run, a key alone is refused as unavailable.
 */
final readonly class RegisterPersonForSession
{
    /**
     * @param  PersonRepository  $people  The caller and the person.
     * @param  PersonReads  $reads  Whether the caller may address the person the call names.
     * @param  Registrations  $registrations  Registers them.
     * @param  RegistrationResources  $resources  The answer.
     * @param  IntegrationKeyService  $keys  The key that calls, where no person does.
     * @param  KeyColumns  $keyColumns  Whether a registration keeps the key that registered it yet.
     */
    public function __construct(
        private PersonRepository $people,
        private PersonReads $reads,
        private Registrations $registrations,
        private RegistrationResources $resources,
        private IntegrationKeyService $keys,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Register them.
     *
     * @param  RegisterPersonForSessionRequest  $request  The person, why, and whether at no charge.
     * @param  Session  $sessionId  The session the path named.
     * @return RegistrationsMade|Refusal A refusal: `noCredential` for a caller that is neither a person
     *                                   nor a key; `unavailable` for a key while the update that keeps it
     *                                   has not run; `unknownReference` naming `personId` for a person not
     *                                   on file or one the caller may not see; the refusals of registering,
     *                                   in their order; what the price quote and the ledger refuse.
     */
    public function __invoke(RegisterPersonForSessionRequest $request, Session $sessionId): RegistrationsMade|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $key = $caller->personId === null && $caller->integrationKeyId !== null ? $this->keys->find($caller->integrationKeyId->value) : null;
        if ($by === null && $key === null) {
            return StandardRefusals::noCredential();
        }
        if ($key !== null && (! $this->keyColumns->isThere('registrations.registered_by_integration_key_id') || ! $this->keyColumns->isThere('session_waitlist_entries.ended_by_integration_key_id'))) {
            return new Refusal(RefusalCode::Unavailable, "You can't register people with an integration key until the update finishes.", 'The migration that keeps the integration key that registered a person has not run.');
        }
        $person = InputRecords::of($request)->one('personId', Person::class);
        if ($person === null || ! $this->reads->isAuthorized($caller, $person)) {
            return ResolveInputIds::unknown('personId');
        }
        $made = $this->registrations->register(new RegistrationAsk($sessionId, $person, [], $by, adminReason: $request->reason(), withoutCharge: $request->withoutCharge(), guestCount: $request->guestCount(), registrarKey: $key, pricingLevelIds: [$request->pricingLevelId()]));

        return $made instanceof Refusal ? $made : $this->resources->made($made);
    }
}
