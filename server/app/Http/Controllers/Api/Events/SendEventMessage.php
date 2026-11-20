<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\SendEventMessageRequest;
use App\Http\Resources\Blasts\Blast;
use App\Models\Events\Event;
use App\Services\Blasts\BlastAnswers;
use App\Services\Events\EventRegistrantMessages;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Send a message to the people registered for an event (docs/design.md EVT-11, MSG-3, MSG-4): one blast to
 * the computed list of its registrants, made and its send ordered now, as Send now orders a blast's. It is
 * sent because a person pressed Send, so no setting holds it. Who it reaches is worked out when the send
 * starts, a registrant's guardians included where the registrant is under 18. The answer is the blast as
 * its read gives it to its maker: its id, its status and how many each channel reaches; no person
 * registered is named in it. The idempotency key is required, so a message sent twice is sent once.
 *
 * An integration key given the permission sends one as a person does, and the blast records the key as who
 * made it and ordered it (API-22). Until the migration that keeps the key has run, a key is refused as
 * unavailable.
 */
final readonly class SendEventMessage
{
    /**
     * @param  EventRegistrantMessages  $messages  Makes and orders the blast.
     * @param  BlastAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who sends it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the blast keeps the key yet.
     */
    public function __construct(
        private EventRegistrantMessages $messages,
        private BlastAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Send it.
     *
     * @param  SendEventMessageRequest  $request  The message.
     * @param  Event  $eventId  The event the path names.
     * @return Blast|Refusal A refusal with code `eventCanceled` for a canceled event; `settingsNeeded` naming
     *                       each setting of the system an email needs that is empty; `noWorkingChannel` for
     *                       a channel no transport in use carries now; `unavailable` for a key while the
     *                       update that keeps it has not run.
     */
    public function __invoke(SendEventMessageRequest $request, Event $eventId): Blast|Refusal
    {
        $caller = Caller::of($request);
        $maker = $this->actors->of($caller);
        if ($maker === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($maker, 'send messages', ['blasts.made_by_integration_key_id', 'blasts.ordered_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $blast = $this->messages->send($eventId, $request->message(), $request->channels(), $caller, $maker);

        return $blast instanceof Refusal ? $blast : $this->answers->one($blast, $caller);
    }
}
