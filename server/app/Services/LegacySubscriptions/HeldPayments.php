<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\Memberships\MembershipBiller;
use App\Http\Resources\LegacySubscriptions\HeldPayment as HeldPaymentResource;
use App\Http\Resources\LegacySubscriptions\HeldPaymentAssignment;
use App\Http\Resources\Memberships\Money as MoneyResource;
use App\Models\Ledger\Payment;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\PaymentMethods;
use App\Support\Api\Caller;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The payments a payment company took for a subscription it runs itself that matched no member here
 * (docs/design.md PAY-55, QUE-3, R308): found by their ids, given as the API gives them, and assigned by
 * an admin to the membership they were for.
 *
 * Assigning one records it as a payment matched to that membership is recorded, once
 * ({@see LegacySubscriptionPayments::recordMatched()}), and links its subscription to the membership as a
 * match by email does: the subscription of the company's id names the membership from then on, or one is
 * made for it, linked by the admin, so the next payment matches directly. It does nothing more: giving one
 * back is a refund, asked under the permission to refund (PRM-14). It runs under the lock the
 * subscription's reports are taken under, with the held payment's row locked, so one assigned twice at
 * once, or beside a report of the same subscription, is assigned once.
 */
final readonly class HeldPayments
{
    /** How long an assignment waits for a report of the same subscription, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  LegacySubscriptionChanges  $changes  The membership the body names.
     * @param  LegacySubscriptions  $subscriptions  The subscription of the company's id.
     * @param  LegacySubscriptionPayments  $payments  Records the payment.
     * @param  PaymentMethods  $methods  The plugin, by its record.
     * @param  LedgerReader  $ledger  The organization's currency, and the payment by its key.
     * @param  NamedLock  $locks  Each subscription's lock.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private LegacySubscriptionChanges $changes,
        private LegacySubscriptions $subscriptions,
        private LegacySubscriptionPayments $payments,
        private PaymentMethods $methods,
        private LedgerReader $ledger,
        private NamedLock $locks,
        private LoggerInterface $log,
    ) {}

    /**
     * A held payment, by its public id; null for none.
     *
     * @param  string  $publicId  Its id.
     */
    public function find(string $publicId): ?HeldPayment
    {
        return HeldPayment::query()->where('public_id', $publicId)->first();
    }

    /**
     * Assign a held payment to a membership. Must be called inside a transaction.
     *
     * @param  HeldPayment  $held  The held payment.
     * @param  string  $membershipId  The membership's public id.
     * @param  Caller  $caller  Who assigns it.
     * @return HeldPayment|Refusal A refusal with code `unknownReference` for a membership there is not or
     *                             whose person the caller may not see; `membershipEnded` for one that has
     *                             ended; `inChargeElsewhere` while the import source bills it;
     *                             `currencyRefused` for a payment in another currency than the
     *                             organization's; `alreadyAssigned` for one assigned or given back already;
     *                             `unavailable` while a report of its subscription holds it past the wait,
     *                             or its plugin is not installed.
     */
    public function assign(HeldPayment $held, string $membershipId, Caller $caller): HeldPayment|Refusal
    {
        $membership = $this->changes->membershipFor($membershipId, $caller);
        if ($membership instanceof Refusal) {
            return $membership;
        }
        $plugin = $this->methods->installedPlugin($held->plugin_id);
        if ($plugin === null || $plugin->recordId === null) {
            return new Refusal(RefusalCode::Unavailable, 'The plugin of this payment\'s payment company is not installed now, so it cannot be assigned.', 'The held payment\'s plugin is not installed.');
        }
        $locked = $this->locked($held);
        if ($locked === null) {
            return new Refusal(RefusalCode::Unavailable, 'A report of this payment\'s subscription is being taken now. Try again in a moment.', 'A report of the same subscription held its lock past the wait.');
        }
        if (! $locked->isHeld()) {
            return new Refusal(RefusalCode::AlreadyAssigned, 'This payment is no longer held: it was assigned or given back already.', 'The held payment is assigned or given back.');
        }
        if ($membership->billed_by !== MembershipBiller::Here) {
            return new Refusal(RefusalCode::InChargeElsewhere, 'The old system still bills this membership, so a payment is not recorded for it here yet.', 'The membership is billed by the import source.', ['membershipId' => 'Billed by the import source.']);
        }
        if ($locked->currency !== $this->ledger->currency()) {
            return new Refusal(RefusalCode::CurrencyRefused, 'This payment is in another currency than the organization\'s, so it is not recorded here. Record it by hand.', 'The held payment\'s currency is not the organization\'s.');
        }
        $subscription = $this->linked($locked, $membership);
        $report = new SubscriptionReport(SubscriptionReportType::PaymentReceived, $locked->subscription_reference, $locked->received_at, $locked->payment_reference, null, new Money($locked->amount, $locked->currency), null, $locked->payer_email);
        $payment = $this->payments->recordMatched($plugin, $report, $subscription, $membership);
        if ($payment instanceof Refusal) {
            return $payment;
        }
        $locked->fill(['assigned_membership_id' => $membership->id, 'assigned_payment_id' => $payment->id]);
        $locked->save();
        $this->log->info('An admin assigned a held payment', ['heldPaymentId' => $locked->public_id, 'membershipId' => $membership->public_id, 'paymentId' => $payment->public_id]);

        return $locked;
    }

    /**
     * A held payment read again under the lock its subscription's reports are taken under, then its row's
     * lock, for the transaction: what an assignment takes before it writes, and what the check of its
     * `If-Match` takes first (docs/design.md API-26).
     *
     * @param  HeldPayment  $held  The held payment.
     * @return ?HeldPayment The held payment, its row locked; null while a report of its subscription holds
     *                      the lock past the wait.
     */
    public function locked(HeldPayment $held): ?HeldPayment
    {
        if (! $this->locks->acquireForTransaction(LegacySubscriptionReportTaker::lockOf($held->plugin_id, $held->subscription_reference), self::LOCK_WAIT_SECONDS)) {
            return null;
        }

        return HeldPayment::query()->whereKey($held->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The answer for a held payment.
     *
     * @param  HeldPayment  $held  The held payment.
     */
    public function getResource(HeldPayment $held): HeldPaymentResource
    {
        $assignment = null;
        if ($held->assigned_membership_id !== null && $held->assigned_payment_id !== null) {
            $membership = Membership::query()->whereKey($held->assigned_membership_id)->firstOrFail();
            $payment = Payment::query()->whereKey($held->assigned_payment_id)->firstOrFail();
            $assignment = new HeldPaymentAssignment($membership->publicId(), $payment->publicId());
        }

        return new HeldPaymentResource(
            $held->publicId(),
            self::idOf((string) $this->methods->pluginIdOf($held->plugin_id)),
            $held->subscription_reference,
            $held->payment_reference,
            MoneyResource::of(new Money($held->amount, $held->currency)),
            $held->received_at,
            $held->payer_email,
            $held->reason,
            $assignment,
            $held->given_back_at,
        );
    }

    /**
     * The subscription of the held payment's id at the company, linked to the membership: the one on
     * record, which names the membership from now on, or one made for it, linked by the admin.
     *
     * @param  HeldPayment  $held  The held payment, locked.
     * @param  Membership  $membership  The membership.
     */
    private function linked(HeldPayment $held, Membership $membership): LegacySubscription
    {
        $subscription = $this->subscriptions->byReference($held->plugin_id, $held->subscription_reference);
        if ($subscription !== null) {
            if ($subscription->membership_id !== $membership->id) {
                $subscription->fill(['membership_id' => $membership->id, 'person_id' => $membership->person_id, 'linked_by' => LegacySubscriptionLinkedBy::Admin]);
                $subscription->save();
            }

            return $subscription;
        }
        $made = new LegacySubscription([
            'plugin_id' => $held->plugin_id,
            'provider_reference' => $held->subscription_reference,
            'payer_email' => $held->payer_email,
            'person_id' => $membership->person_id,
            'membership_id' => $membership->id,
            'amount' => null,
            'currency' => null,
            'interval_months' => null,
            'linked_by' => LegacySubscriptionLinkedBy::Admin,
            'ended_at' => null,
        ]);
        $made->save();

        return $made;
    }

    /**
     * A stored public id as an id.
     *
     * @param  string  $value  The id as stored.
     *
     * @throws \LogicException For a value no record holds, which a stored id never is.
     */
    private static function idOf(string $value): PublicId
    {
        $id = PublicId::fromText($value);

        return $id instanceof PublicId ? $id : throw new \LogicException('A stored public id is always one.');
    }
}
