<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\BillingRunOutcome;
use App\ApiClient\DiscountCode;
use App\ApiClient\DiscountCodeWithClaims;
use App\ApiClient\RecoveryCaseStanding;
use App\ApiClient\RecoveryCause;
use App\ApiClient\RecoveryMethodRequestReason;
use App\ApiClient\RecoveryMethodRequestState;
use App\ApiClient\RenewalHoldReason;
use App\ApiClient\TaxRate;

/**
 * The words of the admin's billing, recovery, tax and discount code pages (docs/design.md PAY-6, PAY-17,
 * PAY-21 to PAY-26, PAY-33, PAY-49, PAY-65 to PAY-72): what a billing run did, why a case of a failed
 * payment opened and where it stands, why a person is asked to save a payment method, why a renewal is
 * on hold, a rate as a percentage, and where a discount code stands on a day. A value a newer server
 * sends that this frontend does not know is read as its key in words ({@see Words::of()}).
 */
final class BillingWords
{
    /**
     * What a billing run did for one payer on one day.
     *
     * @param  BillingRunOutcome|string  $outcome  The outcome.
     */
    public static function runOutcome(BillingRunOutcome|string $outcome): string
    {
        return match ($outcome) {
            BillingRunOutcome::Charged => 'Charged',
            BillingRunOutcome::Invoiced => 'Invoiced',
            BillingRunOutcome::PaidInFull => 'Paid from credit',
            BillingRunOutcome::NoSavedMethod => 'No saved method',
            BillingRunOutcome::LeftOut => 'Skipped',
            BillingRunOutcome::NotInvoiced => 'Failed',
            default => Words::of($outcome),
        };
    }

    /**
     * The badge's classes for what a billing run did: red where it failed or found no method, yellow
     * where it skipped, green where it was paid or charged.
     *
     * @param  BillingRunOutcome|string  $outcome  The outcome.
     */
    public static function runBadge(BillingRunOutcome|string $outcome): string
    {
        return 'badge '.match ($outcome) {
            BillingRunOutcome::NotInvoiced, BillingRunOutcome::NoSavedMethod => 'bg-danger-lt',
            BillingRunOutcome::LeftOut => 'bg-warning-lt',
            BillingRunOutcome::Charged, BillingRunOutcome::PaidInFull => 'bg-success-lt',
            default => 'bg-secondary-lt',
        };
    }

    /**
     * Why a case of a failed payment opened.
     *
     * @param  RecoveryCause|string  $cause  The cause.
     */
    public static function cause(RecoveryCause|string $cause): string
    {
        return match ($cause) {
            RecoveryCause::TryAgainLater => 'Declined for now; it may work later',
            RecoveryCause::NeverWorks => 'The card will never work',
            RecoveryCause::PayerMustAct => 'The payer must act first',
            RecoveryCause::CompanyFault => 'A fault at the payment company',
            RecoveryCause::NoSavedMethod => 'No saved payment method',
            default => Words::of($cause),
        };
    }

    /**
     * Where a case of a failed payment stands.
     *
     * @param  RecoveryCaseStanding|string  $standing  The standing.
     */
    public static function caseStanding(RecoveryCaseStanding|string $standing): string
    {
        return match ($standing) {
            RecoveryCaseStanding::Retrying => 'Retrying',
            RecoveryCaseStanding::WaitingOnMember => 'Waiting on the member',
            RecoveryCaseStanding::WithAdmins => 'With admins',
            RecoveryCaseStanding::Recovered => 'Recovered',
            RecoveryCaseStanding::Ended => 'Closed',
            default => Words::of($standing),
        };
    }

    /**
     * The badge's classes for where a case stands.
     *
     * @param  RecoveryCaseStanding|string  $standing  The standing.
     */
    public static function caseBadge(RecoveryCaseStanding|string $standing): string
    {
        return 'badge '.match ($standing) {
            RecoveryCaseStanding::WithAdmins => 'bg-danger-lt',
            RecoveryCaseStanding::Retrying, RecoveryCaseStanding::WaitingOnMember => 'bg-warning-lt',
            RecoveryCaseStanding::Recovered => 'bg-success-lt',
            default => 'bg-secondary-lt',
        };
    }

    /**
     * Whether a case is still open: retrying, waiting on the member or with admins.
     *
     * @param  RecoveryCaseStanding|string  $standing  The standing.
     */
    public static function caseIsOpen(RecoveryCaseStanding|string $standing): bool
    {
        return in_array($standing, [RecoveryCaseStanding::Retrying, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::WithAdmins], true);
    }

    /**
     * Why a person is asked to save a payment method.
     *
     * @param  RecoveryMethodRequestReason|string  $reason  The reason.
     */
    public static function requestReason(RecoveryMethodRequestReason|string $reason): string
    {
        return match ($reason) {
            RecoveryMethodRequestReason::PluginClosing => 'Their payment company is being replaced',
            RecoveryMethodRequestReason::CardNotTakenOver => 'Their card was not moved over',
            RecoveryMethodRequestReason::LegacySubscriber => 'They pay by an old subscription',
            default => Words::of($reason),
        };
    }

    /**
     * Where a request to save a payment method stands.
     *
     * @param  RecoveryMethodRequestState|string  $state  The state.
     */
    public static function requestState(RecoveryMethodRequestState|string $state): string
    {
        return match ($state) {
            RecoveryMethodRequestState::Pending => 'Waiting',
            RecoveryMethodRequestState::Saved => 'Saved',
            default => Words::of($state),
        };
    }

    /**
     * Why a membership's renewal is on hold, as a sentence.
     *
     * @param  RenewalHoldReason|string  $reason  The reason.
     */
    public static function holdReason(RenewalHoldReason|string $reason): string
    {
        return match ($reason) {
            RenewalHoldReason::TermRefunded => 'Renewal is on hold: the last term was refunded.',
            RenewalHoldReason::TermVoided => 'Renewal is on hold: the last term was voided.',
            RenewalHoldReason::LegacySubscription => 'Renewal is on hold: the member pays by an old subscription at the payment company.',
            default => 'Renewal is on hold: '.strtolower(Words::of($reason)).'.',
        };
    }

    /**
     * Whether an admin resumes a renewal held for this reason: a term refunded or voided.
     *
     * @param  RenewalHoldReason|string  $reason  The reason.
     */
    public static function holdIsResumed(RenewalHoldReason|string $reason): bool
    {
        return $reason === RenewalHoldReason::TermRefunded || $reason === RenewalHoldReason::TermVoided;
    }

    /**
     * A rate in millionths as a percentage: 75000 is `7.5%`.
     *
     * @param  int  $millionths  The rate, in millionths.
     */
    public static function percent(int $millionths): string
    {
        $whole = intdiv($millionths, 10000);
        $rest = rtrim(sprintf('%04d', $millionths % 10000), '0');

        return $whole.($rest === '' ? '' : '.'.$rest).'%';
    }

    /**
     * A percentage as typed, `7.5` or `7.5%`, as millionths: at most four decimal places, from 0 to 100.
     *
     * @param  string  $typed  What was typed.
     * @return ?int The millionths; null where it is not such a percentage.
     */
    public static function millionths(string $typed): ?int
    {
        $typed = trim(rtrim(trim($typed), '%'));
        if (preg_match('/^(\d{1,3})(?:\.(\d{1,4}))?$/', $typed, $parts) !== 1) {
            return null;
        }
        $value = (int) $parts[1] * 10000 + (int) str_pad($parts[2] ?? '', 4, '0');

        return $value <= 1000000 ? $value : null;
    }

    /**
     * Where each rate of a class stands on a day, in the order given: the rate of its tax in force
     * then, one that starts later, or one a later rate replaced.
     *
     * @param  list<TaxRate>  $rates  The class's rates, by the tax's name and then its first day.
     * @param  string  $today  The day, `Y-m-d`.
     * @return list<string> What each says: `In force`, `Starts later` or `Replaced`.
     */
    public static function rateStatuses(array $rates, string $today): array
    {
        $inForce = [];
        foreach ($rates as $index => $rate) {
            if ($rate->startsOn <= $today) {
                $inForce[strtolower($rate->name)] = $index;
            }
        }

        return array_map(static fn (int $index, TaxRate $rate): string => match (true) {
            $rate->startsOn > $today => 'Starts later',
            ($inForce[strtolower($rate->name)] ?? null) === $index => 'In force',
            default => 'Replaced',
        }, array_keys($rates), $rates);
    }

    /**
     * Where a discount code stands on a day: ended at once, not started, past its last day, or active.
     *
     * @param  DiscountCode|DiscountCodeWithClaims  $code  The code.
     * @param  string  $today  The day, `Y-m-d`.
     */
    public static function codeStatus(DiscountCode|DiscountCodeWithClaims $code, string $today): string
    {
        return match (true) {
            $code->endedAt !== null => 'Ended',
            $code->startsOn > $today => 'Scheduled',
            $code->endsOn !== null && $code->endsOn < $today => 'Expired',
            $code->usesAllowed !== null && $code->uses >= $code->usesAllowed => 'Used up',
            default => 'Active',
        };
    }

    /**
     * The badge's classes for where a discount code stands.
     *
     * @param  string  $status  What {@see self::codeStatus()} said.
     */
    public static function codeBadge(string $status): string
    {
        return 'badge '.($status === 'Active' ? 'bg-success-lt' : ($status === 'Scheduled' ? 'bg-info-lt' : 'bg-secondary-lt'));
    }

    /**
     * What a discount code takes off: an amount, or a share as a percentage.
     *
     * @param  DiscountCode|DiscountCodeWithClaims  $code  The code.
     */
    public static function takesOff(DiscountCode|DiscountCodeWithClaims $code): string
    {
        if ($code->amountOff !== null) {
            return MoneyWords::money($code->amountOff);
        }

        return self::percent($code->shareOffMillionths ?? 0);
    }

    /**
     * The days a whole number of days ago from one moment to another, never below nothing.
     *
     * @param  \DateTimeImmutable  $since  The first moment.
     * @param  \DateTimeImmutable  $now  Now.
     */
    public static function daysSince(\DateTimeImmutable $since, \DateTimeImmutable $now): int
    {
        return $now < $since ? 0 : (int) $since->diff($now)->days;
    }
}
