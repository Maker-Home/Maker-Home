<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\SendAdminMessageRequest;
use App\Http\Resources\People\AdminMessage as MessageAnswer;
use App\Models\Notifications\AdminMessage;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Notifications\AdminMessages;
use App\Services\Notifications\AdminMessagesInclude;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Write to one person from their page (docs/design.md ADM-2, MSG-8): an admin's page of a person calls it
 * from the Messages section, with what to say. The message is kept with who wrote it, and the person is told
 * as the notification `person.messageFromAdmin`, on the channels they chose, by email and chat direct message,
 * naming the sender by display name and carrying no address. A person who has no email address and no chat
 * account that works is refused, and nothing is kept. A second message with the same words to the same person
 * in a day tells them once, and is kept with no delivery. An integration key given the permission writes as
 * the key. A repeat under the same `Idempotency-Key` writes nothing more.
 */
final readonly class SendAdminMessage
{
    /**
     * @param  AdminMessages  $messages  Writes it.
     * @param  AdminMessagesInclude  $answers  The answer.
     * @param  ActedByCaller  $actors  Who writes it: the caller's person, or an integration key.
     */
    public function __construct(
        private AdminMessages $messages,
        private AdminMessagesInclude $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * Write it.
     *
     * @param  SendAdminMessageRequest  $request  What to say.
     * @param  Person  $personId  The person the path names.
     * @return MessageAnswer|Refusal The message written. A refusal: `noCredential` for a caller who is neither a
     *                               person on file nor a key; `noWorkingChannel` for a person with no email
     *                               address and no chat account that works.
     */
    public function __invoke(SendAdminMessageRequest $request, Person $personId): MessageAnswer|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $written = $this->messages->write($personId, $by, $request->text());

        return $written instanceof AdminMessage ? $this->answers->one($personId, $written, $caller) : $written;
    }
}
