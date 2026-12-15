<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Requests\Sessions\SendSessionMessageRequest;
use App\Http\Resources\Sessions\SessionMessageSent;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Sessions\SessionRegistrantMessages;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Message the class (docs/design.md EVT-11, EVT-46, NTF-3): a message to the people registered for a session,
 * each told on the channels they chose, a guardian of one under 18 among them, and written into each
 * registration's thread where it has one open, so a reply comes back there. The answer is how many people it
 * told; nobody is named in it. The idempotency key is required, so a message sent twice is sent once.
 *
 * An integration key given the permission sends one as a person does, and each thread records the key as who
 * wrote it (API-22).
 */
final readonly class SendSessionMessage
{
    /**
     * @param  SessionRegistrantMessages  $messages  Sends it.
     * @param  ActedByCaller  $actors  Who sends it: the caller's person, or an integration key.
     */
    public function __construct(
        private SessionRegistrantMessages $messages,
        private ActedByCaller $actors,
    ) {}

    /**
     * Send it.
     *
     * @param  SendSessionMessageRequest  $request  The message.
     * @param  Session  $sessionId  The session the path names.
     * @return SessionMessageSent|Refusal A refusal with code `sessionCanceled` for a canceled session.
     */
    public function __invoke(SendSessionMessageRequest $request, Session $sessionId): SessionMessageSent|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $told = $this->messages->send($sessionId, $request->subject(), $request->body(), $caller, $by);

        return $told instanceof Refusal ? $told : new SessionMessageSent($told);
    }
}
