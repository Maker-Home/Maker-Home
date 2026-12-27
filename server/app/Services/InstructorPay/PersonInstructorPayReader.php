<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\SettingsReader;
use App\Enums\InstructorPay\PersonEarningType;
use App\Http\Resources\InstructorPay\PersonInstructorPay;
use App\Http\Resources\Memberships\Money;
use App\Models\InstructorPay\PersonEarning;
use App\Models\InstructorPay\PersonPaymentVoid;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money as Amount;
use App\Support\System\SystemSettings;
use Illuminate\Database\Eloquent\Builder;

/**
 * What one instructor is owed and was paid (INS-5, INS-6, INS-7, P6), worked out from
 * their lines, the approvals and the payments each time, in three statements: what waits for approval and
 * what is approved and on no payment that stands, as they are now, and what the payments that stand of
 * one calendar year come to, by the day each was paid, and the part of that which the `reimbursement` lines
 * came to (PAY-79). Each is one amount in the organization's currency, or null where there is no line. While the
 * migration that adds the lines is pending there are none, and while the one that adds the payments is
 * pending nothing is paid.
 */
final readonly class PersonInstructorPayReader
{
    /**
     * @param  PersonEarningReader  $reader  The lines that wait and the lines owed.
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  MembershipDays  $days  This year, where the organization is.
     * @param  SettingsReader  $settings  The organization's currency, which every line is in.
     */
    public function __construct(
        private PersonEarningReader $reader,
        private PayArrangementTables $tables,
        private MembershipDays $days,
        private SettingsReader $settings,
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
            return new PersonInstructorPay(null, null, null, null);
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $waiting = self::total($this->reader->waiting()->where('person_id', $person->id), $currency);
        $due = self::total($this->reader->owed()->where('person_id', $person->id), $currency);
        $paid = null;
        $reimbursed = null;
        if ($this->tables->paymentsAreThere()) {
            $paidLines = PersonEarning::query()
                ->join('person_payment_lines', 'person_payment_lines.person_earning_id', '=', 'person_earnings.id')
                ->join('person_payments', 'person_payments.id', '=', 'person_payment_lines.person_payment_id')
                ->where('person_payments.person_id', $person->id)
                ->whereBetween('person_payments.paid_on', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)])
                ->whereNotIn('person_payments.id', PersonPaymentVoid::query()->select('person_payment_id'));
            $reimbursed = self::total((clone $paidLines)->where('person_earnings.type', PersonEarningType::Reimbursement->value), $currency, true);
            $paid = self::total($paidLines, $currency, true);
        }

        return new PersonInstructorPay($waiting, $due, $paid, $reimbursed);
    }

    /**
     * What some lines come to, added up in one statement, or null where there is none. Every line is in the
     * organization's currency, since a line in another is refused when it is written.
     *
     * @param  Builder<PersonEarning>  $lines  The lines.
     * @param  string  $currency  The organization's currency.
     * @param  bool  $joined  Whether the query joins other tables, so the lines' columns are named with their table.
     */
    private static function total(Builder $lines, string $currency, bool $joined = false): ?Money
    {
        $row = $lines->reorder()
            ->selectRaw($joined ? 'count(*) as total_count, sum(person_earnings.amount) as total_amount' : 'count(*) as total_count, sum(amount) as total_amount')
            ->toBase()->first();
        if ($row === null || (int) $row->total_count === 0) {
            return null;
        }

        return Money::of(new Amount((int) $row->total_amount, $currency));
    }
}
