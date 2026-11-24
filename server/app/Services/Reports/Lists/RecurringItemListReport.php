<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Reports\ListReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Items\RecurringItemState;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\RecurringItems\ListRecurringItemsRequest;
use App\Models\Items\RecurringItem;
use App\Services\Items\Items;
use App\Services\Items\RecurringItemReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\Money\MoneyReportWords;
use App\Support\Items\RecurringItemFilter;
use App\Support\Items\RecurringItemView;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The list of recurring items, declared as a report (docs/design.md REP-3, ADM-1, SVC-7), so it can be
 * saved as a view, exported and sent on a schedule: every holding on file by the end of a day, the oldest
 * first, under the search and the filters of the list `listRecurringItems` by the same names. It reads its rows through
 * the list's own query ({@see RecurringItemReader::listQuery()}), each value checked by the list's own
 * rules, and each holding read whole as the list reads it, so where it stands, what it costs and how far
 * it is paid are as the list works them out now. It needs the permission that lists recurring items, and
 * holds personal data. Every field of a holding is its holder's account, so a row is kept only for a
 * caller who sees that class on its holder, and a filter is refused to a caller who does not see that
 * class for everyone, as the list refuses it (SEC-10). Words are found in the holder's names and email
 * address, as the list finds them for a caller who sees those of everyone, and the search asks that of
 * whoever runs it, since a run is worked for no caller.
 */
final readonly class RecurringItemListReport implements ListReport
{
    /** How many holdings are read at once. */
    private const int BATCH = 500;

    /**
     * @param  RecurringItemReader  $reader  The list's own query, and each holding read whole.
     * @param  Items  $items  The item a filter names.
     * @param  MembershipDays  $days  Today, where each holding stands.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private Items $items,
        private MembershipDays $days,
        private ListFilters $filters,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'recurringItemList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Recurring items';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every recurring item on file by the end of a day, such as a storage unit held each month: its holder, the item, its state, what it costs and how far it is paid.';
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
            new ReportNumber('Paid through', 'The last day its payments cover.'),
            new ReportNumber('Next due on', 'The day its next charge is due, none once it ends.'),
        ];
    }

    /**
     * The search and the filters of the list of recurring items, by their names there and in its order.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('search', 'Words each found in the holder\'s display name, legal name or email address, two characters or more.', filters: VisibilityClass::Account, asks: VisibilityClass::Profile->seenWith()),
            new ReportParameter('itemId', 'Only holdings of this service, by its id.', filters: VisibilityClass::Account),
            new ReportParameter('state', 'Only holdings that stand so today.', array_map(static fn (RecurringItemState $state): string => $state->value, RecurringItemState::cases()), filters: VisibilityClass::Account),
            new ReportParameter('expiringBefore', 'Only holdings active or in grace today whose last paid day is before this day, in the organization\'s days.', filters: VisibilityClass::Account),
            new ReportParameter('included', 'Only the holdings whose latest term was given under an item\'s included units, with true; only those whose latest term was not, with false.', ['true', 'false'], filters: VisibilityClass::Account),
            new ReportParameter('billedBy', 'Only holdings this system bills, or only those the store they came from still bills.', array_map(static fn (MembershipBiller $biller): string => $biller->value, MembershipBiller::cases()), filters: VisibilityClass::Account),
        ];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('holder', 'Holder', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('item', 'Item', ReportColumnType::Text),
            new ReportColumn('state', 'State', ReportColumnType::Text),
            new ReportColumn('amount', 'Amount', ReportColumnType::Money, VisibilityClass::Money, totaled: true),
            new ReportColumn('startedOn', 'Started on', ReportColumnType::Date),
            new ReportColumn('paidThrough', 'Paid through', ReportColumnType::Date),
            new ReportColumn('nextDueOn', 'Next due on', ReportColumnType::Date),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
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
     * The permission that lists recurring items.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersRecurringItemView];
    }

    /**
     * It holds personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * What its list's operation asks for everyone beside its permission: nothing, since the list leaves
     * out the rows of a holder whose account the caller may not see, and asks that class for everyone
     * only of a filter, which each parameter asks itself.
     *
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function listClasses(): array
    {
        return [];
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
     * A row tells that its holder holds a recurring item, which is their account.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Account;
    }

    /**
     * A past day tells when each holding was taken, which is of the class its rows already ask.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The total of Amount over every holding the query finds, each currency apart.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $byCurrency = [];
        foreach ($this->holdings($query) as $view) {
            $amount = $view->amount();
            $byCurrency[$amount->currency] = ($byCurrency[$amount->currency] ?? 0) + $amount->amount;
        }

        return ['amount' => MoneyReportWords::totals($byCurrency)];
    }

    /**
     * The holdings on file at the query's moment that the list's filters keep, in the list's order. A
     * filter the list would refuse, or an item not on file, finds none.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $today = $this->days->today();
        $rows = [];
        foreach ($this->holdings($query) as $view) {
            $rows[] = new ReportRowValues($view->holder->publicId(), [
                'holder' => $view->holder->display_name,
                'item' => $view->item->name,
                'state' => $view->stateOn($today)->value,
                'amount' => $view->amount(),
                'startedOn' => $view->holding->started_on,
                'paidThrough' => $view->facts->paidThrough,
                'nextDueOn' => $view->facts->nextDueOn(),
            ]);
            if (count($rows) > $limit) {
                return $rows;
            }
        }

        return $rows;
    }

    /**
     * Each holding the query finds, read whole, a batch at a time, each batch's facts read together.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @return iterable<RecurringItemView>
     */
    private function holdings(ReportQuery $query): iterable
    {
        if (! $this->filters->accepts(new ListRecurringItemsRequest, $query->parameters)) {
            return;
        }
        $itemKey = null;
        $itemId = $query->parameter('itemId');
        if ($itemId !== null) {
            $item = $this->items->find($itemId);
            if ($item === null) {
                return;
            }
            $itemKey = $item->id;
        }
        $state = $query->parameter('state');
        $included = $query->parameter('included');
        $billedBy = $query->parameter('billedBy');
        $search = $query->parameter('search');
        $words = $search === null ? [] : preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);
        $filter = new RecurringItemFilter(
            itemKey: $itemKey,
            state: $state === null ? null : RecurringItemState::from($state),
            expiringBefore: $query->parameter('expiringBefore'),
            included: $included === null ? null : $included === 'true',
            billedBy: $billedBy === null ? null : MembershipBiller::from($billedBy),
            words: $words === false ? [] : $words,
            searchesProfile: true,
        );
        foreach ($this->reader->listQuery($filter)->where('created_at', '<=', $query->atText())->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<RecurringItem> $batch */
            $batch = array_values($chunk->all());
            yield from $this->reader->views($batch);
        }
    }
}
