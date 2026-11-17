<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Enums\Integrations\PluginWork;
use App\Enums\LegacySubscriptions\HeldPaymentReason;
use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\MembershipDueItems;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Services\Recovery\MethodRequests;
use App\Support\Integrations\InstalledPlugin;
use Psr\Log\LoggerInterface;

/**
 * The end of a subscription the payment company runs itself, as the company reports it (docs/design.md
 * PAY-56, PAY-59, INT-16): the report that confirms a member's move to a saved method.
 *
 * The subscription is marked ended at the company's own time, so it no longer holds its membership's
 * renewal here ({@see LegacySubscriptionHold}). The membership runs to its paid-through day, and the end is
 * not taken as resigning. Where its payer has a saved method that can be charged, the billing schedule
 * renews the membership from its next term with it, and nothing is sent. Where they have none, they are
 * sent the request to save one ({@see MethodRequests}). Whether a move is done is worked out from the
 * saved method and the subscription's record, and nothing is stored for it (P6).
 *
 * An end older than a payment on record changes nothing, and a second report of an end finds it ended.
 * While the import source bills the membership, a shadow row says it would have ended (MIG-37).
 */
final readonly class LegacySubscriptionEnds
{
    /**
     * @param  LegacySubscriptions  $subscriptions  Finds the subscription, and whether another still holds the membership.
     * @param  MembershipDueItems  $dueItems  The membership's payer.
     * @param  PaymentMethods  $methods  The payer's saved method.
     * @param  MethodRequests  $requests  Asks a payer with none to save one.
     * @param  LegacyShadowRows  $shadow  What an end would have done while the import source bills.
     * @param  MembershipDays  $days  The payment company's day of a moment.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private LegacySubscriptions $subscriptions,
        private MembershipDueItems $dueItems,
        private PaymentMethods $methods,
        private MethodRequests $requests,
        private LegacyShadowRows $shadow,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Act on a report of an end, once it is kept. Must be called inside the transaction the report is taken in.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call reported it, with a record.
     * @param  LegacySubscriptionReport  $kept  The report, as kept.
     * @param  ?string  $payerEmail  The payer's email address the report carries, which links a subscription no record has the id of.
     */
    public function ended(InstalledPlugin $plugin, LegacySubscriptionReport $kept, ?string $payerEmail): void
    {
        if ($plugin->recordId === null) {
            throw new \LogicException('An end is acted on from a plugin on record.');
        }
        $subscription = $this->subscriptions->byReference($plugin->recordId, $kept->subscription_reference)
            ?? $this->subscriptions->linkByEmail($plugin->recordId, $kept->subscription_reference, $payerEmail);
        if ($subscription instanceof HeldPaymentReason) {
            $this->log->info('The end of a subscription that matches no member is kept in its history alone', ['reportId' => $kept->public_id, 'reason' => $subscription->value]);

            return;
        }
        if ($subscription->ended_at !== null) {
            return;
        }
        if ($this->subscriptions->paidAfter($subscription, $kept->reported_at)) {
            $this->log->info('The end of a subscription is older than a payment on record, and changes nothing', ['legacySubscriptionId' => $subscription->public_id]);

            return;
        }
        $membership = Membership::query()->whereKey($subscription->membership_id)->first() ?? throw new \LogicException('A subscription\'s membership is always on file.');
        if ($membership->billed_by !== MembershipBiller::Here) {
            $this->shadow->write($subscription, LegacyShadowRowType::Ended, $this->days->dayOf($kept->reported_at), null, $kept->public_id);
            $this->log->info('The end of a legacy subscription is kept in its history with a shadow row alone while the import source bills its membership', ['legacySubscriptionId' => $subscription->public_id]);

            return;
        }
        $subscription->fill(['ended_at' => $kept->reported_at]);
        $subscription->save();
        $this->log->info('A legacy subscription ended at the payment company', ['legacySubscriptionId' => $subscription->public_id]);
        if ($this->subscriptions->membershipInForce($subscription) === null || $this->subscriptions->holding($membership) !== null) {
            return;
        }
        $payer = $this->dueItems->payerOf($membership);
        if ($this->canBeCharged($payer)) {
            $this->log->info('A legacy subscription\'s membership is billed here from its next term, with the saved method', ['legacySubscriptionId' => $subscription->public_id]);

            return;
        }
        $this->requests->start([$payer], RecoveryMethodRequestReason::LegacySubscriber, null);
    }

    /**
     * Whether a person has a saved method the billing schedule can charge now, as the schedule judges it.
     *
     * @param  Person  $payer  The person.
     */
    private function canBeCharged(Person $payer): bool
    {
        $method = $this->methods->savedFor($payer);
        $plugin = $method === null ? null : $this->methods->pluginOf($method);

        return $plugin !== null && $plugin->fits() === true && PluginWork::Ongoing->allowedIn($plugin->state);
    }
}
