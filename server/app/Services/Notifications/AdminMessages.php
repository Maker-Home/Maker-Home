<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Jobs\Notifications\SendAdminMessageNotice;
use App\Models\Notifications\AdminMessage;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\Recipient;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * The messages admins write to one person from the person's page (docs/design.md ADM-2, MSG-8, P6, P12): the
 * one writer and reader of {@see AdminMessage}. A message is written where the person can be reached by email
 * or by chat direct message, as the one decider of channels answers it for what the system sends by itself
 * ({@see ChannelChoice::reaches()}), and refused otherwise. The notice is sent by a job pushed in the
 * transaction that wrote the message, so a message rolled back tells nobody; it goes on the channels the
 * person chose ({@see AdminMessageNotices}). No count of its own holds: the caller's rate limit class does
 * (SEC-7). Whether the person was reached is read from the messages of the row's origin, never kept.
 */
final readonly class AdminMessages
{
    /** The channels a message from an admin goes on. */
    private const array CHANNELS = [Channel::Email, Channel::ChatDirectMessage];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a message is written in. Its default connection is asked at each call.
     * @param  ChannelChoice  $channels  Whether the person can be reached.
     * @param  MessageRecords  $records  The deliveries of a page of messages.
     * @param  Dispatcher  $jobs  Pushes the notice of a message.
     * @param  KeyColumns  $keyColumns  Writes who wrote a message.
     * @param  CursorPager  $pager  Pages a person's messages.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ChannelChoice $channels,
        private MessageRecords $records,
        private Dispatcher $jobs,
        private KeyColumns $keyColumns,
        private CursorPager $pager,
        private LoggerInterface $log,
    ) {}

    /**
     * Write a message to a person, inside a transaction of its own, and push its notice.
     *
     * @param  Person  $to  The person written to.
     * @param  ActedBy  $by  Who writes it: a person, or an integration key.
     * @param  string  $text  What they wrote, 1 to 4,000 characters, already checked.
     * @return AdminMessage|Refusal The message. A refusal with code `noWorkingChannel` for a person with no
     *                              email address and no chat account that works.
     */
    public function write(Person $to, ActedBy $by, string $text): AdminMessage|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($to, $by, $text): AdminMessage|Refusal {
            if (! $this->reachable($to)) {
                return new Refusal(RefusalCode::NoWorkingChannel, "You can't message this person. They have no email or chat account that works.", 'The person has no address on email or chat direct message that is not on the do-not-send list.');
            }
            $message = new AdminMessage([
                'person_id' => $to->id,
                ...$this->keyColumns->columns($by, 'admin_messages', 'written'),
                'text' => $text,
            ]);
            $message->save();
            $this->jobs->dispatch(new SendAdminMessageNotice($message->public_id));
            $this->log->info('An admin wrote to a person', ['adminMessageId' => $message->public_id, 'personId' => $to->public_id]);

            return $message;
        });
    }

    /**
     * One page of the messages admins wrote to a person, the newest first.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<AdminMessage>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = AdminMessage::query()->where('person_id', $person->id)->orderByDesc('id');

        /** @var Page<AdminMessage>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A message by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?AdminMessage
    {
        return AdminMessage::query()->where('public_id', $publicId)->first();
    }

    /**
     * The person a message was written to.
     *
     * @param  AdminMessage  $message  The message.
     */
    public function personOf(AdminMessage $message): Person
    {
        return Person::query()->whereKey($message->person_id)->firstOrFail();
    }

    /**
     * The people who wrote some messages, read in one statement; a message an integration key wrote has none.
     *
     * @param  list<AdminMessage>  $messages  The messages.
     * @return array<int, Person> By the writers' row keys.
     */
    public function writersOf(array $messages): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (AdminMessage $message): ?int => $message->written_by_person_id, $messages), static fn (?int $key): bool => $key !== null)));

        return $keys === [] ? [] : Person::query()->whereIn('id', $keys)->get()->keyBy('id')->all();
    }

    /**
     * The deliveries of some messages, read in one statement: the messages of the system each one's notice
     * recorded, the oldest first.
     *
     * @param  list<AdminMessage>  $messages  The messages.
     * @return array<string, list<Message>> By the message's public id; one with none is left out.
     */
    public function deliveriesOf(array $messages): array
    {
        return $this->records->ofOrigins(array_map(static fn (AdminMessage $message): string => $message->public_id, $messages));
    }

    /**
     * Move the messages to and by the person a merge merges away to the person it keeps (MEM-14).
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveForMerge(PersonMerge $merge): void
    {
        foreach (AdminMessage::personColumns() as $column) {
            foreach (AdminMessage::query()->where($column, $merge->from->id)->orderBy('id')->get() as $message) {
                $message->movePersonReference($column, $merge);
            }
        }
    }

    /**
     * Whether the person can be reached on either channel a message from an admin goes on.
     *
     * @param  Person  $person  The person.
     */
    private function reachable(Person $person): bool
    {
        foreach (self::CHANNELS as $channel) {
            if ($this->channels->reaches($channel, Recipient::person($person))) {
                return true;
            }
        }

        return false;
    }
}
