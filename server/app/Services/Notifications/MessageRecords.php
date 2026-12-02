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
use Illuminate\Database\ConnectionResolverInterface;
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
     * @param  ConnectionResolverInterface  $connections  The transaction each write runs in. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The time of each change.
     * @param  CursorPager  $pager  Pages a person's messages.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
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
     * The messages recorded for some fingerprints, in one read.
     *
     * @param  list<string>  $dedupeKeys  The fingerprints, each of what caused a message, the notification, the recipient and the channel.
     * @return array<string, Message> By fingerprint; one with no message recorded is not there.
     */
    public function findManyByDedupe(array $dedupeKeys): array
    {
        if ($dedupeKeys === []) {
            return [];
        }
        $found = [];
        foreach (Message::query()->whereIn('dedupe_key', array_values(array_unique($dedupeKeys)))->get() as $message) {
            $found[(string) $message->dedupe_key] = $message;
        }

        return $found;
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
     * @param  bool  $test  Whether it is a test an admin sends themselves.
     * @param  ?int  $broadcastId  The row key of the broadcast it is a message of (MSG-4); null for a notification.
     * @param  ?string  $origin  What caused it, as the notification's origin; null for a broadcast's.
     *
     * @throws \JsonException When a parameter cannot be written as JSON.
     * @throws \LogicException When the same message was recorded and cannot be read back.
     */
    public function record(?string $notificationKey, Recipient $recipient, Channel $channel, Destination $destination, array $parameters, string $dedupeKey, bool $test = false, ?int $broadcastId = null, ?string $origin = null): Message
    {
        try {
            return $this->connections->connection()->transaction(function () use ($notificationKey, $recipient, $channel, $destination, $parameters, $dedupeKey, $test, $broadcastId, $origin): Message {
                $message = new Message([
                    'person_id' => $recipient->person?->id,
                    'notification_key' => $notificationKey,
                    'channel' => $channel,
                    'address' => $destination->address,
                    'place' => $destination->place,
                    'plugin_id' => $destination->pluginRecordId,
                    'outside_message_ref' => null,
                    'state' => MessageState::Waiting,
                    'state_changed_at' => $this->now(),
                    'sent_at' => null,
                    'parameters' => self::parametersText($parameters),
                    'dedupe_key' => $dedupeKey,
                    'test' => $test,
                    'broadcast_id' => $broadcastId,
                    'origin' => $origin,
                    'reply_token_fingerprint' => null,
                ]);
                $message->save();

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->findByDedupe($dedupeKey) ?? throw new \LogicException('A message recorded at the same moment is not found.');
        }
    }

    /**
     * The message with a public id; null when there is none.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?Message
    {
        return Message::query()->where('public_id', $publicId)->first();
    }

    /**
     * Whether the same message went to the same place today already: the same notification, to the same
     * address or shared place, filled with the same plain values, and not failed (NTF-7). A test is no
     * message of this type.
     *
     * @param  string  $notificationKey  The notification.
     * @param  Destination  $destination  Where it would go.
     * @param  array<string, string>  $parameters  The plain values it would be filled with.
     *
     * @throws \JsonException When a parameter cannot be written as JSON.
     */
    public function sentAlikeToday(string $notificationKey, Destination $destination, array $parameters): bool
    {
        $query = Message::query()->where('notification_key', $notificationKey)->where('test', false)
            ->where('parameters', self::parametersText($parameters))
            ->where('state', '!=', MessageState::Failed->value)
            ->where('created_at', '>=', $this->startOfDay());
        $destination->address === null
            ? $query->where('place', $destination->place)->where('plugin_id', $destination->pluginRecordId)
            : $query->whereRaw('lower(address) = lower(?)', [$destination->address]);

        return $query->exists();
    }

    /**
     * How many messages have gone, or are going, to an address today, whatever the notification: every
     * one that did not fail, a test left out (SEC-14, R80).
     *
     * @param  string  $address  The address, ignoring case.
     */
    public function toAddressToday(string $address): int
    {
        return Message::query()->whereRaw('lower(address) = lower(?)', [$address])->where('test', false)
            ->where('state', '!=', MessageState::Failed->value)
            ->where('created_at', '>=', $this->startOfDay())
            ->count();
    }

    /**
     * Mark a message taken by a transport.
     *
     * @param  Message  $message  The message.
     * @param  int  $pluginRecordId  The transport's row key.
     * @param  SentMessage  $sent  What the transport answered.
     * @param  ?string  $replyToken  The reply token it carried, kept only as its fingerprint; null for none.
     */
    public function markSent(Message $message, int $pluginRecordId, SentMessage $sent, #[\SensitiveParameter] ?string $replyToken = null): void
    {
        $this->connections->connection()->transaction(function () use ($message, $pluginRecordId, $sent, $replyToken): void {
            $message->fill([
                'reply_token_fingerprint' => $replyToken === null ? null : self::replyTokenFingerprint($replyToken),
                'plugin_id' => $pluginRecordId,
                'outside_message_ref' => $sent->outsideMessageId,
                'state' => MessageState::Sent,
                'state_changed_at' => $this->now(),
                'sent_at' => CarbonImmutable::instance($sent->sentAt)->utc(),
            ]);
            $message->save();
        });
    }

    /**
     * The fingerprint a reply token is kept as (SEC-32).
     *
     * @param  string  $token  The token.
     */
    public static function replyTokenFingerprint(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', 'messageReplyToken:'.$token);
    }

    /**
     * The message of one of some notifications, carried by one transport, that a reply answers: the one whose
     * reply token is the reference given, or whose outside id it is; null for none.
     *
     * @param  string  $reference  The reply token, or the transport's own id for the message.
     * @param  list<string>  $notificationKeys  The notifications a reply may answer.
     * @param  int  $pluginRecordId  The row key of the transport that hands the reply in.
     */
    public function answeredBy(#[\SensitiveParameter] string $reference, array $notificationKeys, int $pluginRecordId): ?Message
    {
        return Message::query()->whereIn('notification_key', $notificationKeys)->where('plugin_id', $pluginRecordId)
            ->where(static function (Builder $query) use ($reference): void {
                $query->where('reply_token_fingerprint', self::replyTokenFingerprint($reference))->orWhere('outside_message_ref', $reference);
            })
            ->orderBy('id')->first();
    }

    /**
     * The messages one cause sent, the oldest first: those recorded with its origin.
     *
     * @param  list<string>  $origins  The causes' origins.
     * @return array<string, list<Message>> By origin; one that sent none is left out.
     */
    public function ofOrigins(array $origins): array
    {
        if ($origins === []) {
            return [];
        }
        $found = [];
        foreach (Message::query()->whereIn('origin', array_values(array_unique($origins)))->orderBy('id')->get() as $message) {
            $found[(string) $message->origin][] = $message;
        }

        return $found;
    }

    /**
     * Mark a message that no transport took.
     *
     * @param  Message  $message  The message.
     * @param  ?int  $pluginRecordId  The transport that refused it; null when none was there to try.
     */
    public function markFailed(Message $message, ?int $pluginRecordId): void
    {
        $this->connections->connection()->transaction(function () use ($message, $pluginRecordId): void {
            $message->fill(['plugin_id' => $pluginRecordId ?? $message->plugin_id, 'state' => MessageState::Failed, 'state_changed_at' => $this->now()]);
            $message->save();
        });
    }

    /**
     * The message a transport's own id names, locked until the caller's transaction ends.
     *
     * @param  string  $outsideMessageId  The transport's id for it.
     */
    public function lockByOutsideMessageId(string $outsideMessageId): ?Message
    {
        return Message::query()->where('outside_message_ref', $outsideMessageId)->orderBy('id')->lockForUpdate()->first();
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
     * How many messages of some notifications a person has been sent since midnight UTC, a test left out.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $notificationKeys  The notifications counted.
     */
    public function sentToday(Person $person, array $notificationKeys): int
    {
        if ($notificationKeys === []) {
            return 0;
        }

        return Message::query()->where('person_id', $person->id)->whereIn('notification_key', $notificationKeys)->where('test', false)
            ->whereIn('state', [MessageState::Sent->value, MessageState::Delivered->value, MessageState::Bounced->value, MessageState::Complained->value])
            ->where('created_at', '>=', $this->startOfDay())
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
     * The plain parameters as the record keeps them.
     *
     * @param  array<string, string>  $parameters  The parameters.
     *
     * @throws \JsonException When a parameter cannot be written as JSON.
     */
    private static function parametersText(array $parameters): string
    {
        return json_encode((object) $parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Midnight UTC today, where a day's counts begin.
     */
    private function startOfDay(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->startOfDay();
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
