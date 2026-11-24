<?php

declare(strict_types=1);

namespace App\Services\Reports\Messages;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\MailingLists\MailingListType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * How the subscribed mailing lists grew over a period (docs/design.md REP-4, MSG-3, MSG-5): for each
 * subscribed list not retired by the period's end, and each month the period touches, the addresses on
 * it at the end of the month's last day in the period, the addresses that subscribed in that part of the
 * month, and the unsubscribes that took an address off it then, one from every list included. Whether an
 * address is on a list at a moment is the one rule of the lists, asked of it
 * ({@see ListSubscriptions::subscribedAt()}), and what changed in a month is read beside it
 * ({@see ListSubscriptions::changesBetween()}): two statements a month for every list together.
 *
 * A computed list follows the roll, whose own reports give its past, so it is not here. The do-not-send
 * list keeps no past and is not taken out: an address on it is counted on a list it is subscribed to,
 * though no email goes to it. A row is about a list and names no address, so it holds no personal data,
 * and it stores nothing. A holding of the lists' permission can be limited to some lists; a row of
 * another list would tell more than that, so it is run only by a caller who holds it for every record
 * ({@see WholeReport}).
 */
final readonly class ListSizesReport implements WholeReport
{
    /**
     * @param  ListSubscriptions  $subscriptions  Who was on each list, and what changed.
     * @param  MembershipDays  $days  Where each day starts and ends.
     */
    public function __construct(
        private ListSubscriptions $subscriptions,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'listSizes';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Mailing list sizes';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each subscribed mailing list and each month of the period, the addresses on it at the month\'s end, and how many subscribed and unsubscribed in the month.';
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
            new ReportNumber('List', 'Each subscribed list made by the period\'s end and not retired by then, named as it is now. A list that follows a set of people is not here: its size follows the member roll. The do-not-send list is not taken out.'),
            new ReportNumber('Day', 'The month\'s last day, or the period\'s last day where that comes first. A month that ends before the list was made has no row.'),
            new ReportNumber('Addresses', 'The addresses on the list at the end of the day: each whose last choice about the list by then, a subscription to it or an unsubscribe from it or from every list, is a subscription.'),
            new ReportNumber('Subscribed', 'The addresses that subscribed to the list in the month, from the period\'s first day where the month starts before it.'),
            new ReportNumber('Unsubscribed', 'The unsubscribes in the same days that took an address off the list, an unsubscribe from every list included.'),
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
     * Its columns: what changed is totaled, the sizes are not.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('list', 'List', ReportColumnType::Text),
            new ReportColumn('day', 'Day', ReportColumnType::Date),
            new ReportColumn('addresses', 'Addresses', ReportColumnType::Integer),
            new ReportColumn('subscribed', 'Subscribed', ReportColumnType::Integer, totaled: true),
            new ReportColumn('unsubscribed', 'Unsubscribed', ReportColumnType::Integer, totaled: true),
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
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that reads mailing lists.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MessagesMailingListView];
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
     * One row for each subscribed list and each month the period touches, by the list's name and then the
     * day.
     *
     * @param  ReportQuery  $query  The days and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        /** @var list<MailingList> $lists */
        $lists = MailingList::query()->where('type', MailingListType::Subscribed->value)->where('created_at', '<=', $query->atText())
            ->where(static function (Builder $retired) use ($query): void {
                $retired->whereNull('retired_at')->orWhere('retired_at', '>', $query->atText());
            })
            ->orderBy('name')->orderBy('id')->limit($limit + 1)->get()->all();
        if ($lists === []) {
            return [];
        }
        $months = [];
        foreach ($this->months($query) as [$first, $last]) {
            $end = $last === $query->to ? $query->at : $this->days->momentOf($last);
            $months[] = [
                'day' => $last,
                'end' => $end,
                'on' => $this->subscriptions->subscribedAt($end, $lists),
                'changes' => $this->subscriptions->changesBetween($this->days->startOf($first), $end, $lists),
            ];
        }
        $rows = [];
        foreach ($lists as $list) {
            foreach ($months as $month) {
                if ($list->created_at->greaterThan($month['end'])) {
                    continue;
                }
                if (count($rows) > $limit) {
                    return $rows;
                }
                $rows[] = new ReportRowValues(null, [
                    'list' => $list->name,
                    'day' => $month['day'],
                    'addresses' => count($month['on'][$list->id] ?? []),
                    'subscribed' => $month['changes'][$list->id]['subscribed'] ?? 0,
                    'unsubscribed' => $month['changes'][$list->id]['unsubscribed'] ?? 0,
                ]);
            }
        }

        return $rows;
    }

    /**
     * The part of each month the period touches, as its first and its last day, `Y-m-d`, in order.
     *
     * @param  ReportQuery  $query  The days.
     * @return list<array{string, string}>
     */
    private function months(ReportQuery $query): array
    {
        $months = [];
        $first = $query->from;
        while ($first <= $query->to) {
            $monthEnd = (new \DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d');
            $last = min($monthEnd, $query->to);
            $months[] = [$first, $last];
            $first = (new \DateTimeImmutable($last))->modify('+1 day')->format('Y-m-d');
        }

        return $months;
    }
}
