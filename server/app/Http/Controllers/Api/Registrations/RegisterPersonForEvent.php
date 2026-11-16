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
 * has signed the waiver holds it back in nothing, as for a person's own (AGR-5). It is refused without an
 * `Idempotency-Key` (API-4).
 */
final readonly class RegisterPersonForEvent
{
    /**
     * @param  PersonRecords  $people  The caller and the person.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the person.
     * @param  Registrations  $registrations  Registers them.
     * @param  RegistrationAnswers  $answers  The answer.
     */
    public function __construct(
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private Registrations $registrations,
        private RegistrationAnswers $answers,
    ) {}

    /**
     * Register them.
     *
     * @param  RegisterPersonForEventRequest  $request  The person, why, and whether at no charge.
     * @param  Event  $eventId  The event the path named.
     * @return RegistrationsMade|Refusal A refusal: `unknownReference` naming `personId` for a person not on
     *                                   file or one the caller may not see; the refusals of registering, in
     *                                   their order; what the price quote and the ledger refuse.
     */
    public function __invoke(RegisterPersonForEventRequest $request, Event $eventId): RegistrationsMade|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $person = $this->people->find($request->personId());
        if ($person === null || ! in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true)) {
            return new Refusal(RefusalCode::UnknownReference, 'That person is not on file.', 'personId names no person the caller may see.', ['personId' => 'No such person.']);
        }
        $made = $this->registrations->register(new RegistrationAsk($eventId, $person, [], $by, adminReason: $request->reason(), withoutCharge: $request->withoutCharge(), guestCount: $request->guestCount()));

        return $made instanceof Refusal ? $made : $this->answers->made($made);
    }
}
