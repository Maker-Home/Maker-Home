<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassRequests;

use App\Enums\Catalogue\Permission;
use App\Enums\ClassRequests\ClassRequestMessageWrittenAs;
use App\Http\Requests\ClassRequests\SendClassRequestMessageRequest;
use App\Http\Resources\ClassRequests\ClassRequestMessage as MessageResource;
use App\Models\ClassRequests\ClassRequest;
use App\Models\ClassRequests\ClassRequestMessage;
use App\Services\ClassRequests\ClassRequestAuthorization;
use App\Services\ClassRequests\ClassRequestMessageResources;
use App\Services\ClassRequests\ClassRequestMessages;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Write a message about a class suggestion (docs/design.md EVT-17, EVT-46): one operation for both sides of its
 * thread. The person who suggested it writes to the stewards of its area now; a steward of its area, or an admin
 * who manages every class request, writes to the person. What the caller is to the suggestion decides what the
 * message is written as and who is told, and each recipient is told on the channels they chose; neither side
 * learns the other's address. A suggestion that names no area has no thread, and one that ended takes no new
 * message. A writer has a number of messages an hour. A repeat under the same `Idempotency-Key` writes nothing
 * more.
 */
final readonly class SendClassRequestMessage
{
    /**
     * @param  ClassRequestMessages  $messages  Writes it.
     * @param  ClassRequestMessageResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who writes it: the caller's person, or an integration key.
     * @param  ClassRequestAuthorization  $authorization  Whether the caller manages every request or those of some areas.
     */
    public function __construct(
        private ClassRequestMessages $messages,
        private ClassRequestMessageResources $resources,
        private ActedByCaller $actors,
        private ClassRequestAuthorization $authorization,
    ) {}

    /**
     * Write it.
     *
     * @param  SendClassRequestMessageRequest  $request  What to say.
     * @param  ClassRequest  $classRequestId  The suggestion the path names.
     * @return MessageResource|Refusal The message written. A refusal: `noCredential` for a caller who is neither a
     *                                 person on file nor a key; `messagingClosed` for a request that names no
     *                                 area, or one that ended.
     */
    public function __invoke(SendClassRequestMessageRequest $request, ClassRequest $classRequestId): MessageResource|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $as = match (true) {
            $by->person !== null && $by->person->id === $classRequestId->person_id => ClassRequestMessageWrittenAs::Member,
            $by->isKey(), $this->authorization->areaKeys($caller, Permission::EventsClassRequestEdit) === null => ClassRequestMessageWrittenAs::Admin,
            default => ClassRequestMessageWrittenAs::Steward,
        };
        $written = $this->messages->write($classRequestId, $by, $as, $request->text());

        return $written instanceof ClassRequestMessage ? $this->resources->of($classRequestId, [$written], $caller)[0] : $written;
    }
}
