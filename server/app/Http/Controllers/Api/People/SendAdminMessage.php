<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\SendAdminMessageRequest;
use App\Http\Resources\People\AdminMessage as MessageResource;
use App\Http\Resources\Reference;
use App\Models\Notifications\AdminMessage;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Notifications\AdminMessages;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Write to one person from their page (docs/design.md ADM-2, MSG-8): an admin's page of a person calls it
 * from the Messages section, with what to say and whom it is sent as. The message is kept with who wrote it
 * and the sender shown, and the person is told as the notification `person.messageFromAdmin`, on the channels
 * they chose, by email and chat direct message, naming the sender chosen, the admin by display name or the
 * organization's general sender, and carrying no address. A person who has no email address and no chat
 * account that works is refused, and nothing is kept. Every message is sent, the same words twice in a day
 * included. An integration key given the permission writes as the key, named "An admin" where it is sent as
 * the admin. A repeat under the same `Idempotency-Key` writes nothing more.
 */
final readonly class SendAdminMessage
{
    /**
     * @param  AdminMessages  $messages  Writes it.
     * @param  ActedByCaller  $actors  Who writes it: the caller's person, or an integration key.
     */
    public function __construct(
        private AdminMessages $messages,
        private ActedByCaller $actors,
    ) {}

    /**
     * Write it.
     *
     * @param  SendAdminMessageRequest  $request  What to say, and whom it is sent as.
     * @param  Person  $personId  The person the path names.
     * @return MessageResource|Refusal The message written. A refusal: `noCredential` for a caller who is neither a
     *                                 person on file nor a key; `channelUnsupported` for a person with no email
     *                                 address and no chat account that works.
     */
    public function __invoke(SendAdminMessageRequest $request, Person $personId): MessageResource|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $written = $this->messages->write($personId, $by, $request->text(), $request->sentAs());
        if (! $written instanceof AdminMessage) {
            return $written;
        }

        // The writer is the caller, who is given their own name and their own key.
        return new MessageResource(
            $written->publicId(),
            $personId->publicId(),
            $by->person === null ? null : Reference::of($by->person),
            $by->key === null ? null : Reference::of($by->key),
            $written->text,
            $written->sent_as,
            $written->sender_shown,
            $written->created_at,
        );
    }
}
