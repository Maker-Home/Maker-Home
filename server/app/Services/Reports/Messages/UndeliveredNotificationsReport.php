<?php

declare(strict_types=1);

namespace App\Services\Reports\Messages;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The notifications that could not be delivered over a period (docs/design.md REP-4, MSG-8, NTF-8,
 * REP-9): for each notification and channel, the messages that bounced or failed in the period and the
 * people they were for. A message counts where it is no broadcast's and not a test, its state is bounced or
 * failed, and its state changed in the period; neither state changes again, so a past period gives what
 * was true then. It is compared with the period before.
 *
 * A row names its notification as the admin's list of notifications does, from its key in the catalogue,
 * and keeps the key beside it, so a key the catalogue no longer has is still found. The messages recorded
 * with no notification are a broadcast's, and a broadcast's are left out; a message with none that is counted is
 * named for what it is ({@see NO_NOTIFICATION}), never left blank.
 *
 * It is read from the record of messages in one statement and stores nothing. A row is about a
 * notification and names nobody, no address and no message's text, so it holds no personal data. The
 * record's permission can be limited to some people; a count over everyone's messages tells more than
 * that, so it is run only by a caller who holds it for every record ({@see WholeReport}).
 */
final readonly class UndeliveredNotificationsReport implements WholeReport
{
    /** What a row of messages that were no notification is named. */
    private const string NO_NOTIFICATION = 'Not a notification';

    /**
     * The statement of the rows. Its bindings, in order: the two states, the period's first moment and its
     * last, then the most rows.
     */
    private const string ROWS = <<<'SQL'
        SELECT notification_key, channel, count(*) AS messages, count(DISTINCT person_id) AS people
        FROM messages
        WHERE broadcast_id IS NULL AND NOT test AND state IN (?, ?) AND state_changed_at >= ? AND state_changed_at <= ?
        GROUP BY notification_key, channel
        ORDER BY count(*) DESC, notification_key NULLS LAST, channel
        LIMIT ?
        SQL;

    /**
     * @param  MembershipDays  $days  Where the period starts.
     * @param  ConnectionResolverInterface  $connections  Reads the rows. Its default connection is asked at each call.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'undeliveredNotifications';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Notifications not delivered';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each notification and channel, the messages in the period that bounced or that no transport took, and how many people they were for.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Notification', 'The notification, by its name in the catalogue of notifications. A message that was no notification reads "'.self::NO_NOTIFICATION.'". A broadcast\'s message and a test are not counted.'),
            new ReportNumber('Key', 'The notification\'s key, which names it where the catalogue no longer has it.'),
            new ReportNumber('Channel', 'The channel the message went by, or was to.'),
            new ReportNumber('Messages', 'The messages whose state became bounced or failed in the period. Bounced is a message the transport reported could not be delivered; failed is one no transport took. Neither changes again.'),
            new ReportNumber('People', 'The different people those messages were for. A post to a shared place is for nobody.'),
        ];
    }

    /**
     * It has no parameter of its own.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
    }

    /**
     * Its columns: the messages are totaled.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('notification', 'Notification', ReportColumnType::Text),
            new ReportColumn('key', 'Key', ReportColumnType::Text),
            new ReportColumn('channel', 'Channel', ReportColumnType::Text),
            new ReportColumn('messages', 'Messages', ReportColumnType::Integer, totaled: true),
            new ReportColumn('people', 'People', ReportColumnType::Integer),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
    }

    /**
     * It sets the period before beside its own.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
    }

    /**
     * The permission that reads the record of messages.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MessagesMessageView, Permission::MessagesMessageMineView];
    }

    /**
     * It holds no personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A past day tells nothing of a person.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * One row for each notification and channel with a message not delivered in the period, the most
     * first.
     *
     * @param  ReportQuery  $query  The days and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $from = $this->days->startOf($query->from)->format('Y-m-d H:i:s.uP');
        $bindings = [MessageState::Bounced->value, MessageState::Failed->value, $from, $query->atText(), $limit + 1];
        $rows = [];
        foreach ($this->connections->connection()->select(self::ROWS, $bindings) as $row) {
            /** @var object{notification_key: ?string, channel: string, messages: int|string, people: int|string} $row */
            $channel = Channel::tryFrom($row->channel);
            $rows[] = new ReportRowValues(null, [
                'notification' => self::nameOf($row->notification_key),
                'key' => $row->notification_key,
                'channel' => $channel === null ? $row->channel : self::words($channel),
                'messages' => (int) $row->messages,
                'people' => (int) $row->people,
            ]);
        }

        return $rows;
    }

    /**
     * A notification by its name, as the admin's list of notifications names it: each dotted part of its key
     * in words, joined by a colon, `security.passwordChanged` reading "Security: password changed". A key
     * the catalogue no longer has reads the same way, and a message with no notification by what it is.
     *
     * @param  ?string  $key  The notification's key; null for none.
     */
    private static function nameOf(?string $key): string
    {
        if ($key === null) {
            return self::NO_NOTIFICATION;
        }

        return ucfirst(implode(': ', array_map(static fn (string $part): string => mb_strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $part)), explode('.', $key))));
    }

    /**
     * A channel in words.
     *
     * @param  Channel  $channel  The channel.
     */
    private static function words(Channel $channel): string
    {
        return match ($channel) {
            Channel::Email => 'Email',
            Channel::ChatDirectMessage => 'Chat direct message',
            Channel::ChatChannel => 'Chat channel',
            Channel::Text => 'Text message',
        };
    }
}
