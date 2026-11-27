<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Registrations\RegisterPersonForEventRequest;
use App\Http\Resources\Registrations\RegistrationsMade;
use App\Models\Events\Event;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\Registrations;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;

/**
 * Register a person for an event, as an admin (docs/design.md EVT-3), with a reason kept on the
 * registration: at no charge, which confirms it at once, or with an invoice raised to the person for the
 * seat and the materials, left for them to pay, which confirms it once paid. Nobody's saved method is
 * charged. The checks of registering are the same as a person's own, in the same order; whether the person
 * has signed what the event asks holds it back in nothing, as for a person's own (AGR-5). It is refused without an
 * `Idempotency-Key` (API-4).
 *
 * An integration key given the permission registers a person as an admin does, and the registration
 * records the key as who registered it (API-22). A key sent beside a person's token registers as that
 * person. Until the migration that keeps the key has run, a key alone is refused as unavailable.
 */
final readonly class RegisterPersonForEvent
{
    /**
     * @param  PersonRecords  $people  The caller and the person.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the person.
     * @param  Registrations  $registrations  Registers them.
     * @param  RegistrationAnswers  $answers  The answer.
     * @param  IntegrationKeyService  $keys  The key that calls, where no person does.
     * @param  KeyColumns  $keyColumns  Whether a registration keeps the key that registered it yet.
     */
    public function __construct(
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private Registrations $registrations,
        private RegistrationAnswers $answers,
        private IntegrationKeyService $keys,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Register them.
     *
     * @param  RegisterPersonForEventRequest  $request  The person, why, and whether at no charge.
     * @param  Event  $eventId  The event the path named.
     * @return RegistrationsMade|Refusal A refusal: `noCredential` for a caller that is neither a person
     *                                   nor a key; `unavailable` for a key while the update that keeps it
     *                                   has not run; `unknownReference` naming `personId` for a person not
     *                                   on file or one the caller may not see; the refusals of registering,
     *                                   in their order; what the price quote and the ledger refuse.
     */
    public function __invoke(RegisterPersonForEventRequest $request, Event $eventId): RegistrationsMade|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $key = $caller->personId === null && $caller->integrationKeyId !== null ? $this->keys->find($caller->integrationKeyId->value) : null;
        if ($by === null && $key === null) {
            return StandardRefusals::noCredential();
        }
        if ($key !== null && (! $this->keyColumns->isThere('event_registrations.registered_by_integration_key_id') || ! $this->keyColumns->isThere('event_waitlist_entries.ended_by_integration_key_id'))) {
            return new Refusal(RefusalCode::Unavailable, "You can't register people with an integration key until the update finishes.", 'The migration that keeps the integration key that registered a person has not run.');
        }
        $person = $this->people->find($request->personId());
        if ($person === null || ! in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true)) {
            return new Refusal(RefusalCode::UnknownReference, 'That person was not found.', 'personId names no person the caller may see.', ['personId' => 'No such person.']);
        }
        $made = $this->registrations->register(new RegistrationAsk($eventId, $person, [], $by, adminReason: $request->reason(), withoutCharge: $request->withoutCharge(), guestCount: $request->guestCount(), registrarKey: $key, pricingLevelIds: [$request->pricingLevelId()]));

        return $made instanceof Refusal ? $made : $this->answers->made($made);
    }
}
