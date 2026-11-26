<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\PermissionAnswer;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\MessageActivity;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Broadcasts\BroadcastBook;
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use Illuminate\Database\Eloquent\Builder;

/**
 * The message lines of a person's activity (docs/design.md ADM-2, R525, MSG-8): each message sent to
 * them, the same messages listPersonMessages lists, at the moment it was made. Lines at one moment come
 * by the message's id, the greater first, compared byte by byte. A line names the notification, the
 * channel, how its delivery stands, whether it was a test, and, to a caller who may read broadcasts, the
 * broadcast it was of. It never carries the address, a parameter or any text.
 */
final readonly class MessageActivitySource implements ActivitySource
{
    /** The columns a line is read from: never the address or the parameters. */
    private const array COLUMNS = ['id', 'public_id', 'notification_key', 'channel', 'state', 'test', 'broadcast_id', 'created_at'];

    /** How a bound's moment is written into a statement: to the microsecond, with its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  \Closure(): Caller  $caller  Who is calling now, to tell the broadcast only to a caller who may read broadcasts.
     * @param  BroadcastBook  $broadcasts  The broadcasts the messages were of.
     * @param  PermissionAnswer  $permissions  Whether the caller may read broadcasts.
     */
    public function __construct(
        private \Closure $caller,
        private BroadcastBook $broadcasts,
        private PermissionAnswer $permissions,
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
    public function asksReauthentication(): bool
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
     * The person's messages that the bound lets through, newest first, at most the limit: one statement
     * reads them, and, where any was of a broadcast, one may note the caller's use of the permission to read
     * broadcasts and one reads the broadcasts.
     *
     * @param  Person  $person  The person.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function lines(Person $person, ActivityBound $bound, int $limit): array
    {
        $query = Message::query()->where('person_id', $person->id);
        self::bounded($query, $bound);
        $messages = $query->orderByDesc('created_at')->orderByRaw('public_id COLLATE "C" DESC')->limit($limit)->get(self::COLUMNS)->all();
        $broadcastKeys = array_values(array_filter(array_map(static fn (Message $message): ?int => $message->broadcast_id, $messages)));
        $broadcasts = $broadcastKeys !== [] && $this->permissions->holdsForEveryRecord(($this->caller)(), Permission::MessagesBroadcastView) === true ? $this->broadcasts->findManyByKey($broadcastKeys) : [];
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

    /**
     * Keep a query to the messages a bound lets through.
     *
     * @param  Builder<Message>  $query  The query; changed in place.
     * @param  ActivityBound  $bound  Where the lines begin.
     */
    private static function bounded(Builder $query, ActivityBound $bound): void
    {
        if ($bound->moment === null) {
            return;
        }
        if ($bound->afterRecordId === null) {
            $query->where('created_at', $bound->momentIncluded ? '<=' : '<', $bound->moment->format(self::MOMENT_FORMAT));

            return;
        }
        $after = $bound->afterRecordId->value;
        $moment = $bound->moment->format(self::MOMENT_FORMAT);
        $query->where(static fn (Builder $older): Builder => $older->where('created_at', '<', $moment)->orWhere(static fn (Builder $same): Builder => $same->where('created_at', '=', $moment)->whereRaw('public_id COLLATE "C" < ?', [$after])));
    }
}
