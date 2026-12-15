<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionRequests;

use App\Enums\Catalogue\Permission;
use App\Enums\SessionRequests\SessionRequestMessageWrittenAs;
use App\Http\Requests\SessionRequests\SendSessionRequestMessageRequest;
use App\Http\Resources\SessionRequests\SessionRequestMessage as MessageResource;
use App\Models\SessionRequests\SessionRequest;
use App\Models\SessionRequests\SessionRequestMessage;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\SessionRequests\SessionRequestAuthorization;
use App\Services\SessionRequests\SessionRequestMessageResources;
use App\Services\SessionRequests\SessionRequestMessages;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Write a message about a program suggestion (docs/design.md EVT-17, EVT-46): a steward of its area, or an admin
 * who manages every session request, writes to the person who suggested it, who is told on the channels they
 * chose and is never given the writer's address. What the caller is to the suggestion decides what the message
 * is written as. A suggestion that names no area has no thread, and one that ended takes no new message. A
 * writer has a number of messages an hour. A repeat under the same `Idempotency-Key` writes nothing more.
 */
final readonly class SendSessionRequestMessage
{
    /**
     * @param  SessionRequestMessages  $messages  Writes it.
     * @param  SessionRequestMessageResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who writes it: the caller's person, or an integration key.
     * @param  SessionRequestAuthorization  $authorization  Whether the caller manages every request or those of some areas.
     */
    public function __construct(
        private SessionRequestMessages $messages,
        private SessionRequestMessageResources $resources,
        private ActedByCaller $actors,
        private SessionRequestAuthorization $authorization,
    ) {}

    /**
     * Write it.
     *
     * @param  SendSessionRequestMessageRequest  $request  What to say.
     * @param  SessionRequest  $sessionRequestId  The suggestion the path names.
     * @return MessageResource|Refusal The message written. A refusal: `noCredential` for a caller who is neither a
     *                                 person on file nor a key; `messagingClosed` for a request that names no
     *                                 area, or one that ended.
     */
    public function __invoke(SendSessionRequestMessageRequest $request, SessionRequest $sessionRequestId): MessageResource|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $as = $by->isKey() || $this->authorization->areaKeys($caller, Permission::EventsSessionRequestEdit) === null ? SessionRequestMessageWrittenAs::Admin : SessionRequestMessageWrittenAs::Steward;
        $written = $this->messages->write($sessionRequestId, $by, $as, $request->text());

        return $written instanceof SessionRequestMessage ? $this->resources->of($sessionRequestId, [$written], $caller)[0] : $written;
    }
}
