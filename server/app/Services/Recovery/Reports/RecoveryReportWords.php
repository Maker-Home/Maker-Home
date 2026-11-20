<?php

declare(strict_types=1);

namespace App\Services\Recovery\Reports;

use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryCause;

/**
 * The words the reports of failed payments write in their cells (docs/design.md PAY-31, REP-1): a cause
 * and a status for a person, a rate as a percentage and a median of days, each written the same way in
 * every one of them.
 */
final readonly class RecoveryReportWords
{
    /**
     * A cause, for a person.
     *
     * @param  RecoveryCause  $cause  The cause.
     */
    public static function cause(RecoveryCause $cause): string
    {
        return match ($cause) {
            RecoveryCause::TryAgainLater => 'Declined for now',
            RecoveryCause::NeverWorks => 'Card will never work',
            RecoveryCause::PayerMustAct => 'Payer must act',
            RecoveryCause::CompanyFault => 'Payment company fault',
            RecoveryCause::NoSavedMethod => 'No saved method',
            RecoveryCause::SubscriptionNotPaid => 'Subscription not paid',
            RecoveryCause::InvoiceNotPaid => 'Invoice not paid',
        };
    }

    /**
     * Where a case stands, for a person.
     *
     * @param  RecoveryCaseStanding  $standing  The standing.
     */
    public static function standing(RecoveryCaseStanding $standing): string
    {
        return match ($standing) {
            RecoveryCaseStanding::Retrying => 'Retrying',
            RecoveryCaseStanding::WaitingOnMember => 'Waiting on member',
            RecoveryCaseStanding::WithAdmins => 'With admins',
            RecoveryCaseStanding::Recovered => 'Recovered',
            RecoveryCaseStanding::Ended => 'Ended',
        };
    }

    /**
     * One amount over another as a percentage to one decimal place, `66.7%`; null where the whole is
     * nothing.
     *
     * @param  int  $part  The part, in minor units.
     * @param  int  $whole  The whole, in minor units.
     */
    public static function rate(int $part, int $whole): ?string
    {
        return $whole <= 0 ? null : number_format(100 * $part / $whole, 1, '.', '').'%';
    }

    /**
     * The median of some numbers of days: the middle one, or halfway between the two in the middle, `4`
     * or `4.5`; null for none.
     *
     * @param  list<int>  $days  The numbers of days.
     */
    public static function median(array $days): ?string
    {
        if ($days === []) {
            return null;
        }
        sort($days);
        $middle = intdiv(count($days), 2);
        $twice = count($days) % 2 === 1 ? 2 * $days[$middle] : $days[$middle - 1] + $days[$middle];

        return $twice % 2 === 0 ? (string) intdiv($twice, 2) : intdiv($twice, 2).'.5';
    }
}
