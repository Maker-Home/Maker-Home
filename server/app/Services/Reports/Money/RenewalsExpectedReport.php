<?php

declare(strict_types=1);

namespace App\Services\Reports\Money;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Resources\Billing\BillingDueThing;
use App\Models\People\Person;
use App\Services\Billing\BillingAccounts;
use App\Support\Billing\ExpectedRenewal;
use App\Support\Billing\Term;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The renewals expected in the coming weeks (docs/design.md REP-4, REP-1, PAY-33): for each payer and
 * day from today to the last day of the weeks asked, what falls due at its list price as things stand
 * now, whether any of it renews by invoice, and why a held renewal is held. Every figure is the billing
 * schedule's own reading, the one the list of renewals expected gives ({@see BillingAccounts::expectedRenewals()}):
 * nothing is worked out here a second time, and a held renewal is listed on its day and left out of the
 * total as the list leaves it out, as is a renewal a free month covers (PAY-73). It reads the present, so
 * it takes no day ({@see ReportPeriodType::Now}).
 *
 * It asks the permission of the list it reads, and names each payer, so it holds personal data. A row
 * tells what its payer will be asked to pay, which is of the class `money` (SEC-10). The billing schedule
 * is read for every payer at once, but a holding of an item with numbered units is still asked of its
 * included units one by one, so the cost grows with those holdings: it is heavy and runs in the
 * background. A run reads the renewals once for its rows and its totals. It writes nothing.
 */
final readonly class RenewalsExpectedReport implements ReportDefinition
{
    /** The weeks a run may look ahead. */
    private const int MOST_WEEKS = 13;

    /** The weeks it looks ahead where none is asked. */
    private const int WEEKS = 4;

    /** @var \WeakMap<ReportQuery, list<ExpectedRenewal>> The renewals read for each run's query, while that query lives. */
    private \WeakMap $read;

    /**
     * @param  BillingAccounts  $accounts  The renewals expected.
     */
    public function __construct(
        private BillingAccounts $accounts,
    ) {
        $this->read = new \WeakMap;
    }

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'renewalsExpected';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Renewals expected';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The renewals expected in the coming weeks, by payer and day, at list price, as things stand now.';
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
            new ReportNumber('Due', 'The day the renewal falls due, the payer\'s billing day.'),
            new ReportNumber('What renews', 'Each thing that falls due on the day, by its name, in the order it would be invoiced, then each renewal that is held.'),
            new ReportNumber('By invoice', 'Whether any of it is invoiced on the day and paid by hand, never charged to the saved method.'),
            new ReportNumber('Held', 'A renewal that is held is listed on its day with the reasons, and is not counted in the total, since it will not be invoiced while it is held.'),
            new ReportNumber('List total', 'What falls due at list price, before any discount or tax. A renewal a free month covers is marked "(free month)" and is not counted, since nothing is charged for it.'),
        ];
    }

    /**
     * The weeks ahead.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('weeks', 'How many weeks ahead to look, a whole number from 1 to '.self::MOST_WEEKS.'; '.self::WEEKS.' where none is given.', array_map(strval(...), range(1, self::MOST_WEEKS))),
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
            new ReportColumn('dueOn', 'Due', ReportColumnType::Date),
            new ReportColumn('payer', 'Payer', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('things', 'What renews', ReportColumnType::Text),
            new ReportColumn('byInvoice', 'By invoice', ReportColumnType::Boolean),
            new ReportColumn('held', 'Held', ReportColumnType::Text),
            new ReportColumn('listTotal', 'List total', ReportColumnType::Money, VisibilityClass::Money, true),
        ];
    }

    /**
     * It reads the renewals as they stand when it is run.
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
     * The permission of the list of renewals expected.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyBillingRunView];
    }

    /**
     * It names each payer.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is heavy: a holding of an item with numbered units is asked of its included units one by one, so
     * the statements grow with those holdings, and it is run by the worker.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return true;
    }

    /**
     * A row tells what its payer will be asked to pay.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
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
     * The list totals over every payer, each currency apart, a held renewal left out as its total leaves it.
     *
     * @param  ReportQuery  $query  Today and the weeks.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $sums = [];
        foreach ($this->expected($query) as $renewal) {
            $sums[$renewal->listTotal->currency] = ($sums[$renewal->listTotal->currency] ?? 0) + $renewal->listTotal->amount;
        }

        return ['listTotal' => MoneyReportWords::totals($sums)];
    }

    /**
     * A row for each payer and day, the soonest first, as the renewals expected are listed.
     *
     * @param  ReportQuery  $query  Today and the weeks.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $expected = array_slice($this->expected($query), 0, $limit + 1);
        $people = Person::query()->whereIn('public_id', array_values(array_unique(array_map(static fn (ExpectedRenewal $renewal): string => $renewal->payerId, $expected))))->get()->keyBy('public_id');
        $rows = [];
        foreach ($expected as $renewal) {
            $person = $people->get($renewal->payerId);
            if (! $person instanceof Person) {
                continue;
            }
            $reasons = [];
            foreach ($renewal->things as $thing) {
                foreach ($thing->renewalHoldReasons as $reason) {
                    $reasons[$reason->value] = $reason->words();
                }
            }
            $rows[] = new ReportRowValues($person->publicId(), [
                'dueOn' => $renewal->dueOn,
                'payer' => $person->display_name,
                'things' => implode(', ', array_map(static fn (BillingDueThing $thing): string => $thing->freeMonth ? $thing->words.' (free month)' : $thing->words, $renewal->things)),
                'byInvoice' => array_any($renewal->things, static fn (BillingDueThing $thing): bool => $thing->renewsByInvoice),
                'held' => implode('; ', $reasons),
                'listTotal' => $renewal->listTotal,
            ]);
        }

        return $rows;
    }

    /**
     * The renewals expected from today to the last day of the weeks asked, both counted, read once for a
     * run: the engine asks for the rows and the totals with the same query, and what was read for it goes
     * when the query does, so nothing is kept from one run to the next.
     *
     * @param  ReportQuery  $query  Today and the weeks; the engine has refused any weeks but those it lists.
     * @return list<ExpectedRenewal>
     */
    private function expected(ReportQuery $query): array
    {
        if (! isset($this->read[$query])) {
            $weeks = (int) ($query->parameter('weeks') ?? self::WEEKS);
            $this->read[$query] = $this->accounts->expectedRenewals($query->to, Term::addDays($query->to, $weeks * 7 - 1));
        }

        return $this->read[$query];
    }
}
