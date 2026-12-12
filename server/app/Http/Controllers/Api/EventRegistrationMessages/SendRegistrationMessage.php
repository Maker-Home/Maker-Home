<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventRegistrationMessages;

use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Http\Requests\EventRegistrationMessages\SendRegistrationMessageRequest;
use App\Http\Resources\Registrations\RegistrationMessage as MessageResource;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Registrations\RegistrationMessages;
use App\Services\Registrations\RegistrationMessagesInclude;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Write a message about a registration (docs/design.md EVT-46): one operation for both sides of its thread.
 * The person registered, a guardian, whoever registered and paid for them, or the link that manages it,
 * writes to the instructors named on the class; an instructor named on the class writes to the person's
 * side; an admin who manages events, or an integration key given the permission, writes to both. What the
 * caller is to the registration decides what the message is written as and who is told, and a caller who is
 * both registered and an instructor writes as the person's side. Each recipient is told on the channels they
 * chose, and neither side learns the other's address.
 *
 * The person's side writes while the registration is confirmed, its class names an instructor, and the class's
 * time for messages, a set number of days after its last meeting ends, has not passed; an instructor until that
 * same moment, whatever the class's attendance. A writer and a class each have a number of messages an hour. A
 * repeat under the same `Idempotency-Key` writes nothing more.
 */
final readonly class SendRegistrationMessage
{
    /**
     * @param  RegistrationMessages  $messages  Writes it.
     * @param  RegistrationMessagesInclude  $answers  The answer.
     * @param  ActedByCaller  $actors  Who writes it: the caller's person, or an integration key.
     * @param  RecordAuthorization  $authorization  What the caller is to the registration.
     */
    public function __construct(
        private RegistrationMessages $messages,
        private RegistrationMessagesInclude $answers,
        private ActedByCaller $actors,
        private RecordAuthorization $authorization,
    ) {}

    /**
     * Write it.
     *
     * @param  SendRegistrationMessageRequest  $request  What to say.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return MessageResource|Refusal|RefusalResponse The message written. A refusal: `noCredential` for a caller who
     *                                                 is neither a person on file nor a key; `registrationNotValid`
     *                                                 for a registration not confirmed; `messagingClosed` for a
     *                                                 general event, a class with no instructor, or one whose time
     *                                                 for messages has passed; `overLimit` past the writer's or the
     *                                                 class's number in the hour.
     */
    public function __invoke(SendRegistrationMessageRequest $request, Registration $eventRegistrationId): MessageResource|Refusal|RefusalResponse
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        // A key reaches no registration through a relationship, so it writes as an admin.
        $through = $by->isKey() ? [] : $this->authorization->listGrantingRelationships($caller, [Permission::EventsEventRegistrationMessageCreate, Permission::EventsEventRegistrationMessageMineCreate], $eventRegistrationId);
        $written = $this->messages->write($eventRegistrationId, $by, self::writtenAs($through), $request->text());

        return $written instanceof RegistrationMessage ? $this->answers->one($eventRegistrationId, $written, $caller) : $written;
    }

    /**
     * What the caller writes as, from what they are to the registration: the person's side first, so a caller
     * both registered and an instructor writes as the person; an instructor; an admin where they reach it
     * through no relationship.
     *
     * @param  list<Relationship>  $through  The relationships that give the caller the permission.
     */
    private static function writtenAs(array $through): RegistrationMessageWrittenAs
    {
        return match (true) {
            in_array(Relationship::Own, $through, true), in_array(Relationship::ScopeSubject, $through, true) => RegistrationMessageWrittenAs::Student,
            in_array(Relationship::Guardian, $through, true) => RegistrationMessageWrittenAs::Guardian,
            in_array(Relationship::Registrar, $through, true) => RegistrationMessageWrittenAs::Registrar,
            in_array(Relationship::Instructor, $through, true) => RegistrationMessageWrittenAs::Instructor,
            default => RegistrationMessageWrittenAs::Admin,
        };
    }
}
