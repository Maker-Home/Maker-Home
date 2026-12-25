<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\LegacySubscriptions\HeldPaymentReason;
use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\Memberships\MembershipBiller;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Models\Memberships\Membership;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Billing\MembershipDueItems;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\MembershipDetails;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The end of a subscription the payment company runs itself, as the company reports it or as an admin
 * records it by hand (PAY-56, PAY-59, INT-16).
 *
 * The subscription is marked ended at the company's own time, which lifts its hold on the membership's
 * renewal here ({@see LegacySubscriptionHold}). The membership runs to its paid-through day, and the end is
 * not taken as resigning. Where its payer has a saved method that can be charged, the billing schedule
 * renews the membership from its next term with it; where they have none, nothing is sent at the end, and
 * they are told ahead of the renewal that follows as any payer with no such method is (PAY-20). Whether a
 * move is done is worked out from the saved method and the subscription's record, and nothing is stored
 * for it (P6). An end older than a payment on record changes nothing, a second report of an end finds it
 * ended, and while the import source bills the membership a shadow row says it would have ended (MIG-37).
 */
final readonly class LegacySubscriptionEnds
{
    /**
     * @param  LegacySubscriptions  $subscriptions  Finds the subscription, and whether another still holds the membership.
     * @param  MembershipDueItems  $dueItems  The membership's payer.
     * @param  PaymentMethods  $methods  The payer's saved method.
     * @param  LegacyShadowRows  $shadow  What an end would have done while the import source bills.
     * @param  MembershipDays  $days  The payment company's day of a moment.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private LegacySubscriptions $subscriptions,
        private MembershipDueItems $dueItems,
        private PaymentMethods $methods,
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
        $this->end($subscription, $this->days->dayOf($kept->reported_at), ['ended_at' => $kept->reported_at], $kept->public_id);
    }

    /**
     * Act on an end an admin records that no report gave, as a report of it is acted on: the day it ended
     * at the payment company and the admin's note are kept beside when it was recorded. Must be called
     * inside a transaction that holds the subscription's lock and its row.
     *
     * @param  LegacySubscription  $subscription  The subscription, locked.
     * @param  string  $day  The day it ended at the payment company, `Y-m-d`, today or before.
     * @param  string  $note  The admin's note.
     * @return true|Refusal A refusal with code `paidAfterEnd` where a payment the company took after that
     *                      day is on record, so it did not end then.
     */
    public function endedByAdmin(LegacySubscription $subscription, string $day, string $note): true|Refusal
    {
        if ($subscription->ended_at !== null) {
            return true;
        }
        if ($this->subscriptions->paidAfter($subscription, $this->days->momentOf(MembershipDetails::addDays($day, 1)))) {
            return new Refusal(RefusalCode::PaidAfterEnd, 'A payment the payment company took after that day is on record, so the subscription did not end then. Check the day at the payment company.', 'A payment received is reported after the day given.');
        }
        $this->end($subscription, $day, ['ended_at' => $this->days->now(), 'ended_on' => $day, 'end_note' => $note], null);

        return true;
    }

    /**
     * The saved method of a person the billing schedule can charge now, as the schedule judges it; null
     * for none.
     *
     * @param  Person  $payer  The person.
     */
    public function chargeableMethodOf(Person $payer): ?PaymentMethod
    {
        return $this->chargeableMethodsOf([$payer])[$payer->id] ?? null;
    }

    /**
     * The saved method of each of some people that the billing schedule can charge now, as
     * {@see chargeableMethodOf()} judges one, the methods and their plugins read once for them all.
     *
     * @param  list<Person>  $payers  The people.
     * @return array<int, PaymentMethod> By the person's row key; one with none is left out.
     */
    public function chargeableMethodsOf(array $payers): array
    {
        $methods = $this->methods->savedForEach($payers);
        $plugins = $this->methods->installedPlugins(array_values(array_map(static fn (PaymentMethod $method): int => $method->plugin_id, $methods)));
        $chargeable = [];
        foreach ($methods as $personKey => $method) {
            $plugin = $plugins[$method->plugin_id];
            if ($plugin !== null && $plugin->fits() === true && $plugin->state === PluginState::InUse) {
                $chargeable[$personKey] = $method;
            }
        }

        return $chargeable;
    }

    /**
     * Mark the subscription ended and lift its hold, so the billing schedule bills its membership from its
     * next term; while the import source bills the membership, write a shadow row alone.
     *
     * @param  LegacySubscription  $subscription  The subscription, not ended.
     * @param  string  $onDay  The day it ended at the payment company, `Y-m-d`.
     * @param  array<string, mixed>  $end  What is written of the end.
     * @param  ?string  $reportId  The public id of the report of it; null for an end an admin recorded.
     */
    private function end(LegacySubscription $subscription, string $onDay, array $end, ?string $reportId): void
    {
        $membership = Membership::query()->whereKey($subscription->membership_id)->first() ?? throw new \LogicException('A subscription\'s membership is always on file.');
        if ($membership->billed_by !== MembershipBiller::Here) {
            $this->shadow->write($subscription, LegacyShadowRowType::Ended, $onDay, null, $reportId);
            $this->log->info('The end of a legacy subscription is kept with a shadow row alone while the import source bills its membership', ['legacySubscriptionId' => $subscription->public_id]);

            return;
        }
        $subscription->fill($end);
        $subscription->save();
        $this->log->info('A legacy subscription ended at the payment company', ['legacySubscriptionId' => $subscription->public_id, 'byAdmin' => $reportId === null]);
        if ($this->subscriptions->membershipInForce($subscription) !== null && $this->subscriptions->holding($membership) === null
            && $this->chargeableMethodOf($this->dueItems->payerOf($membership)) !== null) {
            $this->log->info('A legacy subscription\'s membership is billed here from its next term, with the saved method', ['legacySubscriptionId' => $subscription->public_id]);
        }
    }
}
