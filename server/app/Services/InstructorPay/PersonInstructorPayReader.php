<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningType;
use App\Http\Resources\InstructorPay\PersonInstructorPay;
use App\Http\Resources\Memberships\Money;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorPaymentVoid;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money as Amount;
use Illuminate\Database\Eloquent\Builder;

/**
 * What one instructor is owed and was paid (docs/design.md INS-5, INS-6, INS-7, P6), worked out from
 * their lines, the approvals and the payments each time, in three statements: what waits for approval and
 * what is approved and on no payment that stands, as they are now, and what the payments that stand of
 * one calendar year come to, by the day each was paid, and the part of that which the `reimbursement` lines
 * came to (INS-13). Each is added up for each currency. While the
 * migration that adds the lines is pending there are none, and while the one that adds the payments is
 * pending nothing is paid.
 */
final readonly class PersonInstructorPayReader
{
    /**
     * @param  InstructorEarningReader  $reader  The lines that wait and the lines owed.
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  MembershipDays  $days  This year, where the organization is.
     */
    public function __construct(
        private InstructorEarningReader $reader,
        private PayArrangementTables $tables,
        private MembershipDays $days,
    ) {}

    /**
     * This calendar year, where the organization is.
     */
    public function thisYear(): int
    {
        return (int) substr($this->days->today(), 0, 4);
    }

    /**
     * What a person is owed and was paid.
     *
     * @param  Person  $person  The instructor.
     * @param  int  $year  The calendar year whose payments are added up.
     */
    public function of(Person $person, int $year): PersonInstructorPay
    {
        if (! $this->tables->earningsAreThere()) {
            return new PersonInstructorPay([], [], [], []);
        }
        $waiting = self::totals($this->reader->waiting()->where('person_id', $person->id));
        $due = self::totals($this->reader->owed()->where('person_id', $person->id));
        $paid = [];
        $reimbursed = [];
        if ($this->tables->paymentsAreThere()) {
            $paidLines = InstructorEarning::query()
                ->join('instructor_payment_lines', 'instructor_payment_lines.instructor_earning_id', '=', 'instructor_earnings.id')
                ->join('instructor_payments', 'instructor_payments.id', '=', 'instructor_payment_lines.instructor_payment_id')
                ->where('instructor_payments.person_id', $person->id)
                ->whereBetween('instructor_payments.paid_on', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)])
                ->whereNotIn('instructor_payments.id', InstructorPaymentVoid::query()->select('instructor_payment_id'));
            $reimbursed = self::totals((clone $paidLines)->where('instructor_earnings.type', InstructorEarningType::Reimbursement->value), true);
            $paid = self::totals($paidLines, true);
        }

        return new PersonInstructorPay($waiting, $due, $paid, $reimbursed);
    }

    /**
     * What some lines come to, added up for each currency, by the currency's code, in one statement.
     *
     * @param  Builder<InstructorEarning>  $lines  The lines.
     * @param  bool  $joined  Whether the query joins other tables, so the lines' columns are named with their table.
     * @return list<Money>
     */
    private static function totals(Builder $lines, bool $joined = false): array
    {
        $grouped = $joined
            ? $lines->reorder()->groupBy('instructor_earnings.currency')->orderBy('instructor_earnings.currency')->selectRaw('instructor_earnings.currency as total_currency, sum(instructor_earnings.amount) as total_amount')
            : $lines->reorder()->groupBy('currency')->orderBy('currency')->selectRaw('currency as total_currency, sum(amount) as total_amount');

        return array_values(array_map(static fn (object $row): Money => Money::of(new Amount((int) ($row->total_amount ?? 0), (string) ($row->total_currency ?? ''))), $grouped->toBase()->get()->all()));
    }
}
