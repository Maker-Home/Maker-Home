<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationEntry;

/**
 * The person whose payment a `payment.disputed` hook is about, as its `personId` names them (docs/design.md
 * PAY-11, NTF-9), with the payment's amount and its day: the payment on the ledger where its charge made one,
 * and the charge itself otherwise, on the day it was ordered in the organization's time zone. Nobody is told
 * about a charge whose payer is not on record, a person who no longer stands, or a dispute no longer there.
 * The payer is told as {@see PersonOfHook} tells a person, at their address for messages and, by email, at
 * the address they sign in with where that is another, since a separate address can be one they stopped reading.
 */
final readonly class PayerOfDisputeHook implements NotificationReceivers
{
    /** The parameter that gives the payment's amount. */
    public const string AMOUNT = 'amount';

    /** The parameter that gives the payment's day. */
    public const string PAID_ON = 'paidOn';

    /**
     * @param  PersonRepository  $people  Finds the payer.
     * @param  Disputes  $disputes  Finds the dispute, its charge and its payment.
     * @param  MembershipDays  $days  The organization's days, which a charge's day is read in.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  PersonOfHook  $person  Tells the payer at each of their addresses.
     */
    public function __construct(
        private PersonRepository $people,
        private Disputes $disputes,
        private MembershipDays $days,
        private NoticeValues $values,
        private PersonOfHook $person,
    ) {}

    /**
     * The payer, at each of their addresses, with the disputed payment's amount and day.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no dispute.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? null;
        $disputeId = $hook->ids['disputeId'] ?? throw new \LogicException("The hook {$hook->name->value} names no dispute.");
        $person = $personId === null ? null : $this->people->find($personId);
        $dispute = $this->disputes->find($disputeId);
        if ($person === null || $dispute === null) {
            return [];
        }
        $payment = $this->disputes->paymentOf($dispute);
        $charge = $this->disputes->chargeOf($dispute);
        [$amount, $paidOn] = $payment === null
            ? [new Money($charge->amount, $charge->currency), $this->days->dayOf($charge->ordered_at)]
            : [new Money($payment->amount, $payment->currency), $payment->received_on];

        return $this->person->of($person, [
            ...$this->values->of($person, $hook),
            self::AMOUNT => LedgerAmounts::words($amount),
            self::PAID_ON => $paidOn,
        ]);
    }
}
