<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Http\Resources\Reference;
use App\Http\Resources\SessionRequests\SessionRequestMessage as MessageResource;
use App\Models\SessionRequests\SessionRequest;
use App\Models\SessionRequests\SessionRequestMessage;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The answers of a class suggestion's messages (docs/design.md EVT-17, EVT-46): each with who wrote it, as a
 * mention of a person is given (SEC-10), or the key that wrote it, for a page in a fixed number of statements.
 */
final readonly class SessionRequestMessageResources
{
    /**
     * @param  SessionRequestMessages  $messages  The messages and who wrote them.
     * @param  IntegrationKeyService  $integrationKeys  The keys that wrote any.
     * @param  PersonMentions  $mentions  Whether the caller is given each writer.
     */
    public function __construct(
        private SessionRequestMessages $messages,
        private IntegrationKeyService $integrationKeys,
        private PersonMentions $mentions,
    ) {}

    /**
     * One page of a suggestion's messages, the newest first.
     *
     * @param  SessionRequest  $request  The suggestion.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who reads it.
     * @return Page<MessageResource>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(SessionRequest $request, PageRequest $page, Caller $caller): Page|Refusal
    {
        $found = $this->messages->page($request, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems($this->of($request, $found->items, $caller));
    }

    /**
     * The answers of some messages of one suggestion, in the order given.
     *
     * @param  SessionRequest  $request  The suggestion.
     * @param  list<SessionRequestMessage>  $messages  Its messages.
     * @param  Caller  $caller  Who reads them.
     * @return list<MessageResource>
     */
    public function of(SessionRequest $request, array $messages, Caller $caller): array
    {
        $writers = array_filter($this->messages->peopleWhoWrote($messages), $this->mentions->givenTo($caller));
        $keys = $this->integrationKeys->referencesOf(array_map(static fn (SessionRequestMessage $message): ?int => $message->written_by_integration_key_id, $messages));

        return array_map(static function (SessionRequestMessage $message) use ($request, $writers, $keys): MessageResource {
            $writer = $message->written_by_person_id === null ? null : ($writers[$message->written_by_person_id] ?? null);

            return new MessageResource(
                $message->publicId(),
                $request->publicId(),
                $writer === null ? null : Reference::of($writer),
                $message->written_by_integration_key_id === null ? null : ($keys[$message->written_by_integration_key_id] ?? null),
                $message->written_as,
                $message->text,
                $message->created_at,
            );
        }, $messages);
    }
}
