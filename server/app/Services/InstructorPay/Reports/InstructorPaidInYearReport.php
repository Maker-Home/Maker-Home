<?php

declare(strict_types=1);

namespace App\Services\InstructorPay\Reports;

use App\Contracts\People\PersonRecords;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentLine;
use App\Services\InstructorPay\InstructorPaymentReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * What each instructor was paid over a period, run for a year for the organization's tax reporting
 * (docs/design.md INS-8, INS-6): a row for each instructor and currency with a payment whose day paid
 * falls in the period and that stands when the report is run, as the part's reader keeps them
 * ({@see InstructorPaymentReader::standingAt()}). Unlike the other reports it reads what is known now and
 * not what was known at the period's end, since it is the total handed on for tax: a payment recorded
 * after the year with a day paid in it belongs to that year, and one voided after the year is left out. A payment's amount is the total of its lines, as the part
 * states it. What was paid is split into pay and reimbursements, the `reimbursement` lines, so that the pay alone
 * is handed on for tax: an amount reimbursed against a receipt is not compensation (INS-13). It names each instructor with their legal name and email address, so it holds personal data;
 * a row tells what its instructor was paid, of the class `money`.
 */
final readonly class InstructorPaidInYearReport implements ReportDefinition
{
    /**
     * @param  InstructorPaymentReader  $payments  The payments that stood at a moment.
     * @param  InstructorPayReportClasses  $classes  The people paid.
     * @param  PersonRecords  $records  Each person's email address.
     * @param  MembershipDays  $days  The moment the report is run.
     */
    public function __construct(
        private InstructorPaymentReader $payments,
        private InstructorPayReportClasses $classes,
        private PersonRecords $records,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructorPaidInYear';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Instructor pay by year';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The total paid to each instructor over a period, run for a year for tax reporting: their legal name, email address, how many payments, and what they came to as pay, as reimbursements and together. It counts every payment dated in the period that stands now, however late it was recorded.';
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
            new ReportNumber('Payment', 'A payment to an instructor whose day paid falls in the period and that stands when the report is run: one recorded after the period is counted, and one voided at any time before the run is not.'),
            new ReportNumber('Payments', 'How many such payments the instructor had.'),
            new ReportNumber('Pay', 'What those payments came to for pay: their lines that are not reimbursements. This is what is handed on for tax.'),
            new ReportNumber('Reimbursements', 'What those payments came to for supplies paid back against a receipt, which is not pay.'),
            new ReportNumber('Total paid', 'What those payments came to, each the total of the lines it paid: pay and reimbursements together.'),
            new ReportNumber('Legal name', 'The instructor\'s legal name and email address as they are now.'),
        ];
    }

    /**
     * It takes none.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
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
            new ReportColumn('legalName', 'Legal name', ReportColumnType::Text, VisibilityClass::Profile),
            new ReportColumn('email', 'Email', ReportColumnType::Text, VisibilityClass::Profile),
            new ReportColumn('payments', 'Payments', ReportColumnType::Integer, VisibilityClass::Money, true),
            new ReportColumn('pay', 'Pay', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('reimbursements', 'Reimbursements', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('totalPaid', 'Total paid', ReportColumnType::Money, VisibilityClass::Money, true),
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
     * The permission that reads instructor pay.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyInstructorPaymentView, Permission::MoneyInstructorPaymentMineView];
    }

    /**
     * It names each instructor.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light: it reads only the payments of the period.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells what its instructor was paid.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past period tells nothing beyond its rows.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The total paid over every instructor, each currency apart.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return InstructorPayReportWords::totals(array_map(static fn (array $paid): array => [
            'pay' => new Money($paid['amount'], $paid['currency'])->minus(new Money($paid['reimbursed'], $paid['currency'])),
            'reimbursements' => new Money($paid['reimbursed'], $paid['currency']),
            'totalPaid' => new Money($paid['amount'], $paid['currency']),
        ], $this->paid($query)), ['pay', 'reimbursements', 'totalPaid']);
    }

    /**
     * A row for each instructor and currency paid, by legal name.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $paid = $this->paid($query);
        $people = $this->classes->people(array_map(static fn (array $one): int => $one['personKey'], $paid));
        $emails = $this->records->emailsOf(array_values($people));
        $found = [];
        foreach ($paid as $one) {
            $person = $people[$one['personKey']] ?? null;
            if ($person === null) {
                continue;
            }
            $found[] = [[$person->legal_name, $person->id, $one['currency']], new ReportRowValues($person->publicId(), [
                'legalName' => $person->legal_name,
                'email' => ($emails[$person->id] ?? null)?->value,
                'payments' => $one['payments'],
                'pay' => new Money($one['amount'], $one['currency'])->minus(new Money($one['reimbursed'], $one['currency'])),
                'reimbursements' => new Money($one['reimbursed'], $one['currency']),
                'totalPaid' => new Money($one['amount'], $one['currency']),
            ])];
        }
        usort($found, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return array_map(static fn (array $one): ReportRowValues => $one[1], array_slice($found, 0, $limit + 1));
    }

    /**
     * How many payments each instructor had in each currency, what they came to, and what of that their
     * `reimbursement` lines came to, of the payments that stand now, in two statements.
     *
     * @param  ReportQuery  $query  The period.
     * @return list<array{personKey: int, currency: string, payments: int, amount: int, reimbursed: int}>
     */
    private function paid(ReportQuery $query): array
    {
        $payments = $this->payments->standingAt($query->from, $query->to, $this->days->now())->get(['id', 'person_id'])->all();
        if ($payments === []) {
            return [];
        }
        $personOf = [];
        foreach ($payments as $payment) {
            /** @var InstructorPayment $payment */
            $personOf[$payment->id] = $payment->person_id;
        }
        $amounts = InstructorPaymentLine::query()->join('instructor_earnings', 'instructor_earnings.id', '=', 'instructor_payment_lines.instructor_earning_id')
            ->whereIn('instructor_payment_lines.instructor_payment_id', array_keys($personOf))
            ->groupBy('instructor_payment_lines.instructor_payment_id', 'instructor_earnings.currency')
            ->selectRaw('instructor_payment_lines.instructor_payment_id as payment_id, instructor_earnings.currency, sum(instructor_earnings.amount) as amount, sum(case when instructor_earnings.type = ? then instructor_earnings.amount else 0 end) as reimbursed', [InstructorEarningType::Reimbursement->value])->toBase()->get()->all();
        $sums = [];
        foreach ($amounts as $row) {
            /** @var object{payment_id: int|string, currency: string, amount: int|string, reimbursed: int|string} $row */
            $personKey = $personOf[(int) $row->payment_id];
            $key = "{$personKey}\0{$row->currency}";
            $sums[$key] ??= ['personKey' => $personKey, 'currency' => $row->currency, 'payments' => 0, 'amount' => 0, 'reimbursed' => 0];
            $sums[$key]['payments']++;
            $sums[$key]['amount'] += (int) $row->amount;
            $sums[$key]['reimbursed'] += (int) $row->reimbursed;
        }

        return array_values($sums);
    }
}
