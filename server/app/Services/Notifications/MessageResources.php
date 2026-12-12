<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Messages\MessageRecord;
use App\Http\Resources\Reference;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Notifications\MessageWriter;
use App\Support\PublicId;

/**
 * The answers of some messages to people (docs/design.md MSG-8, SEC-10), a page's rows or one message's read,
 * read in a fixed number of statements whatever the page holds: the people they went to and the people who
 * wrote them, together; the broadcasts they were of, only for a caller who may read broadcasts, whose names are
 * the admins' own; who wrote each, from the records that caused them ({@see MessageOrigins}); and the integration
 * keys among the writers. A person is given as every person is named, so the answer writer decides whose name
 * the caller is given. The address a message went to is never given.
 */
final readonly class MessageResources
{
    /**
     * @param  MessageSources  $sources  Where each came from.
     * @param  MessageOrigins  $origins  Who wrote each.
     * @param  BroadcastRepository  $broadcasts  The broadcasts they were of.
     * @param  Authorizer  $permissions  Whether the caller may read broadcasts.
     * @param  IntegrationKeyService  $integrationKeys  The keys among the writers.
     */
    public function __construct(
        private MessageSources $sources,
        private MessageOrigins $origins,
        private BroadcastRepository $broadcasts,
        private Authorizer $permissions,
        private IntegrationKeyService $integrationKeys,
    ) {}

    /**
     * The statements the answers of a page are read in at most, beside the page itself: the people, the
     * caller's use of the permission to read broadcasts and the broadcasts, each reader of writers, and the
     * keys.
     *
     * @return positive-int
     */
    public function statements(): int
    {
        return 4 + $this->origins->mostStatements();
    }

    /**
     * The answers of a page's messages, each to a person, without their text.
     *
     * @param  list<Message>  $messages  The messages, each to a person.
     * @param  Caller  $caller  Who is calling.
     * @return list<MessageRecord>
     *
     * @throws \LogicException When a message went to no person, which the lists never give.
     */
    public function rows(array $messages, Caller $caller): array
    {
        return $this->getResources($messages, $caller, false);
    }

    /**
     * The answer of one message, with its text.
     *
     * @param  Message  $message  The message, to a person.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the message went to no person, which its read never gives.
     */
    public function one(Message $message, Caller $caller): MessageRecord
    {
        return $this->getResources([$message], $caller, true)[0];
    }

    /**
     * The answers, read together.
     *
     * @param  list<Message>  $messages  The messages.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $withBody  Whether each carries its text, as a read does.
     * @return list<MessageRecord>
     *
     * @throws \LogicException When a message went to no person.
     */
    private function getResources(array $messages, Caller $caller, bool $withBody): array
    {
        if ($messages === []) {
            return [];
        }
        $writers = $this->origins->writersOf($messages);
        $personKeys = [];
        foreach ($messages as $message) {
            $personKeys[] = $message->person_id ?? throw new \LogicException('A message of a list went to a person.');
            $writerKey = ($writers[$message->id] ?? null)?->personKey;
            if ($writerKey !== null) {
                $personKeys[] = $writerKey;
            }
        }
        $people = Person::query()->whereIn('id', array_values(array_unique($personKeys)))->get()->keyBy('id')->all();
        $keys = $this->integrationKeys->referencesOf(array_values(array_map(static fn (MessageWriter $writer): ?int => $writer->integrationKeyKey, $writers)));
        $broadcastKeys = array_values(array_unique(array_filter(array_map(static fn (Message $message): ?int => $message->broadcast_id, $messages))));
        $seesBroadcasts = $broadcastKeys !== [] && $this->permissions->checkAllRecords($caller, Permission::MessagesBroadcastView) === true;
        $broadcasts = $seesBroadcasts ? $this->broadcasts->findManyByKey($broadcastKeys) : [];

        $resources = [];
        foreach ($messages as $message) {
            $recipient = $people[(int) $message->person_id] ?? throw new \LogicException('A message\'s person is always on file.');
            $writer = $writers[$message->id] ?? null;
            $writerKey = $writer?->personKey;
            $from = $writerKey === null ? null : ($people[$writerKey] ?? null);
            $broadcast = $message->broadcast_id === null ? null : ($broadcasts[$message->broadcast_id] ?? null);
            $registration = $writer?->eventRegistrationId === null ? null : PublicId::fromText($writer->eventRegistrationId);
            $resources[] = new MessageRecord(
                $recipient->publicId(),
                $message->publicId(),
                Reference::of($recipient),
                $this->sources->of($message),
                $from === null ? null : Reference::of($from),
                $writer?->integrationKeyKey === null ? null : ($keys[$writer->integrationKeyKey] ?? null),
                $writer?->sender,
                $message->notification_key,
                $message->channel,
                $message->subject,
                $message->created_at,
                $message->sent_at,
                $message->state,
                $message->test,
                $broadcast === null ? null : Reference::of($broadcast),
                $registration instanceof PublicId ? $registration : null,
                $withBody ? $message->body : null,
            );
        }

        return $resources;
    }
}
