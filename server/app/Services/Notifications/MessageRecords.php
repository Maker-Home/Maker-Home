<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\SentMessage;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/**
 * The record of every message (docs/design.md MSG-8, NTF-8, R42): the one place a {@see Message} is made
 * or changed. Each write is one transaction, joined to the caller's when one is open, and needs somebody
 * known to be acting. What is written is the plain parameters, never a body.
 */
final readonly class MessageRecords
{
    /**
     * @param  ConnectionInterface  $database  The transaction each write runs in.
     * @param  ClockInterface  $clock  The time of each change.
     * @param  CursorPager  $pager  Pages a person's messages.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ClockInterface $clock,
        private CursorPager $pager,
    ) {}

    /**
     * The message recorded for what caused it, the notification, the recipient and the channel.
     *
     * @param  string  $dedupeKey  The fingerprint of the four.
     */
    public function findByDedupe(string $dedupeKey): ?Message
    {
        return Message::query()->where('dedupe_key', $dedupeKey)->first();
    }

    /**
     * Record a message about to be handed to a transport, as waiting. When the same message was recorded
     * by another run at the same moment, that one is answered.
     *
     * @param  ?string  $notificationKey  The notification it is.
     * @param  Recipient  $recipient  Who it is for.
     * @param  Channel  $channel  The channel.
     * @param  Destination  $destination  Where it goes.
     * @param  array<string, string>  $parameters  The plain parameters, never a secret one.
     * @param  string  $dedupeKey  The fingerprint of what it is.
     *
     * @throws \JsonException When a parameter cannot be written as JSON.
     * @throws \LogicException When the same message was recorded and cannot be read back.
     */
    public function record(?string $notificationKey, Recipient $recipient, Channel $channel, Destination $destination, array $parameters, string $dedupeKey): Message
    {
        try {
            return $this->database->transaction(function () use ($notificationKey, $recipient, $channel, $destination, $parameters, $dedupeKey): Message {
                $message = new Message([
                    'person_id' => $recipient->person?->id,
                    'notification_key' => $notificationKey,
                    'channel' => $channel,
                    'address' => $destination->address,
                    'place' => $destination->place,
                    'provider_id' => $destination->providerRecordId,
                    'provider_message_ref' => null,
                    'state' => MessageState::Waiting,
                    'state_changed_at' => $this->now(),
                    'sent_at' => null,
                    'parameters' => json_encode((object) $parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'dedupe_key' => $dedupeKey,
                ]);
                $message->save();

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->findByDedupe($dedupeKey) ?? throw new \LogicException('A message recorded at the same moment is not found.');
        }
    }

    /**
     * Mark a message taken by a transport.
     *
     * @param  Message  $message  The message.
     * @param  int  $providerRecordId  The transport's row key.
     * @param  SentMessage  $sent  What the transport answered.
     */
    public function markSent(Message $message, int $providerRecordId, SentMessage $sent): void
    {
        $this->database->transaction(function () use ($message, $providerRecordId, $sent): void {
            $message->fill([
                'provider_id' => $providerRecordId,
                'provider_message_ref' => $sent->providerMessageId,
                'state' => MessageState::Sent,
                'state_changed_at' => $this->now(),
                'sent_at' => CarbonImmutable::instance($sent->sentAt)->utc(),
            ]);
            $message->save();
        });
    }

    /**
     * Mark a message that no transport took.
     *
     * @param  Message  $message  The message.
     * @param  ?int  $providerRecordId  The transport that refused it; null when none was there to try.
     */
    public function markFailed(Message $message, ?int $providerRecordId): void
    {
        $this->database->transaction(function () use ($message, $providerRecordId): void {
            $message->fill(['provider_id' => $providerRecordId ?? $message->provider_id, 'state' => MessageState::Failed, 'state_changed_at' => $this->now()]);
            $message->save();
        });
    }

    /**
     * The message a transport's own id names, locked until the caller's transaction ends.
     *
     * @param  string  $providerMessageId  The transport's id for it.
     */
    public function lockByProviderMessageId(string $providerMessageId): ?Message
    {
        return Message::query()->where('provider_message_ref', $providerMessageId)->orderBy('id')->lockForUpdate()->first();
    }

    /**
     * Mark what a transport reported about a message, inside the caller's transaction.
     *
     * @param  Message  $message  The message.
     * @param  MessageState  $state  What it reported.
     */
    public function markReported(Message $message, MessageState $state): void
    {
        $message->fill(['state' => $state, 'state_changed_at' => $this->now()]);
        $message->save();
    }

    /**
     * One page of a person's messages, the newest first.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Message>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function pageFor(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Message::query()->where('person_id', $person->id)->orderByDesc('id');

        /** @var Page<Message>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * How many messages of some notifications a person has been sent since midnight UTC.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $notificationKeys  The notifications counted.
     */
    public function sentToday(Person $person, array $notificationKeys): int
    {
        if ($notificationKeys === []) {
            return 0;
        }

        return Message::query()->where('person_id', $person->id)->whereIn('notification_key', $notificationKeys)
            ->whereIn('state', [MessageState::Sent->value, MessageState::Delivered->value, MessageState::Bounced->value, MessageState::Complained->value])
            ->where('created_at', '>=', CarbonImmutable::instance($this->clock->now())->utc()->startOfDay())
            ->count();
    }

    /**
     * Move the merged person's messages to the person kept, inside the merge's transaction.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveForMerge(PersonMerge $merge): void
    {
        foreach (Message::query()->where('person_id', $merge->from->id)->orderBy('id')->lazyById() as $message) {
            $message->person_id = $merge->to->id;
            $message->save();
        }
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
