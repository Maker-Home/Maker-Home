<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Authorizer;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\MessageActivity;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Broadcasts\BroadcastRepository;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedBound;

/**
 * The message lines of a person's activity (ADM-2, MSG-8): each message sent to
 * them, the same messages listPersonMessages lists, at the moment it was made. Lines at one moment come
 * by the message's id, the greater first, compared byte by byte. A line names the notification, the
 * channel, how its delivery stands, whether it was a test, and, to a caller who may read broadcasts, the
 * broadcast it was of. It never carries the address, a parameter or any text.
 */
final readonly class MessageActivitySource implements ActivitySource
{
    /** The columns a line is read from: never the address or the parameters. */
    private const array COLUMNS = ['id', 'public_id', 'notification_key', 'channel', 'state', 'test', 'broadcast_id', 'created_at'];

    /**
     * @param  \Closure(): Caller  $caller  Who is calling now, to tell the broadcast only to a caller who may
     *                                      read broadcasts.
     * @param  BroadcastRepository  $broadcasts  The broadcasts the messages were of.
     * @param  Authorizer  $permissions  Whether the caller may read broadcasts.
     */
    public function __construct(
        private \Closure $caller,
        private BroadcastRepository $broadcasts,
        private Authorizer $permissions,
    ) {}

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Message;
    }

    /**
     * The permission that shows its lines: seeing the person's messages.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MessagesMessageView, Permission::MessagesMessageMineView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function isReauthenticationRequired(): bool
    {
        return false;
    }

    /**
     * The messages sent to the person, counted in one statement.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        return CursorPager::cappedCount(Message::query()->where('person_id', $person->id));
    }

    /**
     * The person's messages that the bound lets through, in its direction, at most the limit: one statement
     * reads them, and, where any was of a broadcast, one may note the caller's use of the permission to read
     * broadcasts and one reads the broadcasts.
     *
     * @param  Person  $person  The person.
     * @param  MergedBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function listLines(Person $person, MergedBound $bound, int $limit): array
    {
        $query = Message::query()->where('person_id', $person->id);
        $bound->keep($query, 'created_at', 'public_id');
        $messages = $bound->ordered($query, 'created_at', 'public_id')->limit($limit)->get(self::COLUMNS)->all();
        $broadcastKeys = array_values(array_filter(array_map(static fn (Message $message): ?int => $message->broadcast_id, $messages)));
        $broadcasts = $broadcastKeys !== [] && $this->permissions->checkAllRecords(($this->caller)(), Permission::MessagesBroadcastView) === true ? $this->broadcasts->findManyByKey($broadcastKeys) : [];
        $lines = [];
        foreach ($messages as $message) {
            $facts = $message->notification_key === null ? [] : ['notificationKey' => $message->notification_key];
            $facts['channel'] = $message->channel->value;
            $facts['status'] = $message->state->value;
            if ($message->test) {
                $facts['test'] = 'true';
            }
            $broadcast = $message->broadcast_id === null ? null : ($broadcasts[$message->broadcast_id] ?? null);
            if ($broadcast !== null) {
                $facts['broadcastId'] = $broadcast->publicId()->value;
            }
            $lines[] = new ActivityLine(MessageActivity::Sent, $message->created_at->toDateTimeImmutable(), $message->publicId(), $facts);
        }

        return $lines;
    }
}
