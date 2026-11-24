<?php

declare(strict_types=1);

namespace App\Services\Reports\Messages;

use App\Contracts\Reports\WholeReport;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Broadcasts\Broadcast;
use App\Services\Broadcasts\BroadcastResults;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * What came of the broadcasts sent lately (docs/design.md REP-4, MSG-4, MSG-8): for each broadcast whose send
 * started in the days asked, and each channel it went by, its recipients and how many of them are
 * waiting, were sent, delivered, bounced, complained of or failed, and for email the addresses that
 * unsubscribed from a link it carried. Every count is the broadcast's own results, read by
 * {@see BroadcastResults::of()} and never a second way, in its fixed number of statements for every broadcast.
 *
 * A message keeps only its latest state, so a bounce reported later changes an earlier count: the report
 * shows the results as they stand when it is run ({@see ReportPeriodType::Now}). A row is about a broadcast
 * and names nobody, so it holds no personal data, and it stores nothing. A holding of the broadcasts'
 * permission can be limited to some mailing lists; a row of a broadcast to another list would tell more than
 * that, so it is run only by a caller who holds it for every record ({@see WholeReport}).
 */
final readonly class BroadcastResultsReport implements WholeReport
{
    /** The days asked where none are given. */
    public const int DEFAULT_DAYS = 90;

    /** The fewest days that may be asked. */
    public const int FEWEST_DAYS = 1;

    /**
     * @param  BroadcastResults  $results  What came of each broadcast's send.
     * @param  MembershipDays  $days  The day each send started.
     */
    public function __construct(
        private BroadcastResults $results,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'broadcastResults';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Broadcast results';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each broadcast sent in the last days and each channel it went by, how many of its messages were sent, delivered, bounced, complained of or failed, as they stand when the report is run.';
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
            new ReportNumber('Broadcast', 'Each broadcast whose send started in the days asked, before the moment the report is run, the newest first. Named as it is now.'),
            new ReportNumber('Started', 'The day its send started.'),
            new ReportNumber('Channel', 'Each channel the broadcast goes by, one row for each.'),
            new ReportNumber('Recipients', 'How many the send goes to on the channel, worked out once when it started. A test is counted nowhere.'),
            new ReportNumber('Waiting', 'Of the recipients, those not handed over yet.'),
            new ReportNumber('Sent', 'Those a transport took, those since delivered, bounced or complained of included.'),
            new ReportNumber('Delivered', 'Those the transport reported delivered.'),
            new ReportNumber('Bounced', 'Those the transport reported could not be delivered.'),
            new ReportNumber('Complained of', 'Those the recipient reported as unwanted.'),
            new ReportNumber('Failed', 'Those not handed over and that will not be: refused, no longer to go, or stopped by a cancel.'),
            new ReportNumber('Unsubscribed', 'For email, the addresses that unsubscribed from a link the broadcast\'s emails carried; empty for any other channel.'),
            new ReportNumber('Counts', 'Each a message\'s latest state, as it stands when the report is run: a bounce reported later moves a message from delivered to bounced.'),
        ];
    }

    /**
     * The days back a send may have started.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('days', 'How many days back a send may have started, a whole number of '.self::FEWEST_DAYS.' or more; '.self::DEFAULT_DAYS.' where none is given.'),
        ];
    }

    /**
     * Its columns: each count is totaled.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('broadcast', 'Broadcast', ReportColumnType::Text),
            new ReportColumn('started', 'Started', ReportColumnType::Date),
            new ReportColumn('channel', 'Channel', ReportColumnType::Text),
            new ReportColumn('recipients', 'Recipients', ReportColumnType::Integer, totaled: true),
            new ReportColumn('waiting', 'Waiting', ReportColumnType::Integer, totaled: true),
            new ReportColumn('sent', 'Sent', ReportColumnType::Integer, totaled: true),
            new ReportColumn('delivered', 'Delivered', ReportColumnType::Integer, totaled: true),
            new ReportColumn('bounced', 'Bounced', ReportColumnType::Integer, totaled: true),
            new ReportColumn('complained', 'Complained of', ReportColumnType::Integer, totaled: true),
            new ReportColumn('failed', 'Failed', ReportColumnType::Integer, totaled: true),
            new ReportColumn('unsubscribed', 'Unsubscribed', ReportColumnType::Integer, totaled: true),
        ];
    }

    /**
     * It shows the results as they stand when it is run.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Now;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that reads broadcasts.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MessagesBroadcastView];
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
     * It is never run for a past day.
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
     * One row for each broadcast started in the days asked and each channel it goes by, the newest send
     * first. A number of days that is not a whole number of the fewest or more finds none.
     *
     * @param  ReportQuery  $query  The moment and the days.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $asked = $query->parameter('days') ?? (string) self::DEFAULT_DAYS;
        if (preg_match('/^[0-9]{1,5}$/', $asked) !== 1 || (int) $asked < self::FEWEST_DAYS) {
            return [];
        }
        $since = $query->at->modify('-'.(int) $asked.' days')->format('Y-m-d H:i:s.uP');
        /** @var list<Broadcast> $broadcasts */
        $broadcasts = Broadcast::query()->whereNotNull('started_at')->where('started_at', '>=', $since)->where('started_at', '<=', $query->atText())
            ->orderByDesc('started_at')->orderByDesc('id')->limit($limit + 1)->get()->all();
        $results = $this->results->of($broadcasts);
        $rows = [];
        foreach ($broadcasts as $broadcast) {
            $started = $broadcast->started_at === null ? null : $this->days->dayOf($broadcast->started_at);
            foreach ($results[$broadcast->id] ?? [] as $channel) {
                if (count($rows) > $limit) {
                    return $rows;
                }
                $rows[] = new ReportRowValues(null, [
                    'broadcast' => $broadcast->name,
                    'started' => $started,
                    'channel' => self::words($channel->channel),
                    'recipients' => $channel->recipients,
                    'waiting' => $channel->waiting,
                    'sent' => $channel->sent,
                    'delivered' => $channel->delivered,
                    'bounced' => $channel->bounced,
                    'complained' => $channel->complained,
                    'failed' => $channel->failed,
                    'unsubscribed' => $channel->unsubscribed,
                ]);
            }
        }

        return $rows;
    }

    /**
     * A channel in words.
     *
     * @param  BroadcastChannel  $channel  The channel.
     */
    private static function words(BroadcastChannel $channel): string
    {
        return match ($channel) {
            BroadcastChannel::Email => 'Email',
            BroadcastChannel::Text => 'Text message',
            BroadcastChannel::ChatChannel => 'Chat channel',
        };
    }
}
