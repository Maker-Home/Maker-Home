<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\SettingsReader;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Http\Resources\LegacySubscriptions\LegacySubscription as LegacySubscriptionResource;
use App\Http\Resources\Memberships\Money as MoneyResource;
use App\Http\Resources\Reference;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\MembershipDueItems;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\Memberships\MembershipDetails;
use App\Support\PublicId;

/**
 * A legacy subscription as the API gives it (PAY-53, PAY-58, PAY-59, P6): what its history
 * says of it now, whether its payment is late, and where its member's move to a saved method stands, each
 * worked out when it is read.
 *
 * The move has three steps, each a day once it is done. The first is the day the membership's payer saved
 * the method the billing schedule can charge now. The second is the day it ended at the payment company:
 * the day an admin gave, or the day of the company's own time of its report. The third, once it has ended,
 * is the day after the membership's paid-through day, from which the schedule bills the membership here.
 * Its payment is late, while it is active, once today is past the day its next payment is expected by the
 * setting's days, as the daily run judges it. How a payer cancels it at the company is its plugin's.
 */
final readonly class LegacySubscriptionResources
{
    /**
     * @param  LegacySubscriptions  $subscriptions  What its history says of it now.
     * @param  LegacySubscriptionsNotPaid  $notPaid  The day its next payment is expected.
     * @param  LegacySubscriptionEnds  $ends  The saved method the schedule can charge now.
     * @param  MembershipDueItems  $dueItems  The membership's payer.
     * @param  MembershipStatuses  $statuses  The membership's paid-through day.
     * @param  PaymentMethods  $methods  The plugin, by its record.
     * @param  MembershipDays  $days  Today, and the day of a moment.
     * @param  SettingsReader  $settings  How many days late a payment is late.
     */
    public function __construct(
        private LegacySubscriptions $subscriptions,
        private LegacySubscriptionsNotPaid $notPaid,
        private LegacySubscriptionEnds $ends,
        private MembershipDueItems $dueItems,
        private MembershipStatuses $statuses,
        private PaymentMethods $methods,
        private MembershipDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * The answer for one subscription.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     */
    public function of(LegacySubscription $subscription): LegacySubscriptionResource
    {
        return $this->many([$subscription])[0];
    }

    /**
     * The answers for some subscriptions, in their order, as {@see of()} answers one: their people, memberships,
     * histories, payers' saved methods and plugins read once for them all, so a page costs what a page of one
     * does (API-5).
     *
     * @param  list<LegacySubscription>  $subscriptions  The subscriptions.
     * @return list<LegacySubscriptionResource>
     *
     * @throws \LogicException When a subscription's person or membership is not on file, which neither ever leaves.
     */
    public function many(array $subscriptions): array
    {
        if ($subscriptions === []) {
            return [];
        }
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (LegacySubscription $subscription): int => $subscription->person_id, $subscriptions))))->get()->keyBy('id')->all();
        /** @var array<int, Membership> $memberships */
        $memberships = Membership::query()->whereKey(array_values(array_unique(array_map(static fn (LegacySubscription $subscription): int => $subscription->membership_id, $subscriptions))))->get()->keyBy('id')->all();
        $ownMemberships = [];
        foreach ($subscriptions as $subscription) {
            $ownMemberships[$subscription->id] = $memberships[$subscription->membership_id] ?? throw new \LogicException('A subscription\'s membership is always on file.');
        }
        $details = $this->subscriptions->getDetailsOf($subscriptions);
        $active = array_values(array_filter($subscriptions, static fn (LegacySubscription $subscription): bool => $subscription->status() === LegacySubscriptionStatus::Active));
        $expected = $this->notPaid->expectedOnEach($active, $details, $memberships);
        $payers = $this->dueItems->payersOf(array_values($memberships));
        $payerPeople = [];
        foreach ($payers as $payer) {
            $payerPeople[$payer->id] = $payer;
        }
        $methods = $this->ends->chargeableMethodsOf(array_values($payerPeople));
        $ended = array_values(array_unique(array_map(static fn (LegacySubscription $subscription): int => $subscription->membership_id, array_filter($subscriptions, static fn (LegacySubscription $subscription): bool => $subscription->ended_at !== null))));
        $standings = $ended === [] ? [] : $this->statuses->getDetailsByMembership(array_values(array_intersect_key($memberships, array_flip($ended))));
        $pluginKeys = array_map(static fn (LegacySubscription $subscription): int => $subscription->plugin_id, $subscriptions);
        $pluginIds = $this->methods->pluginIdsOf($pluginKeys);
        $plugins = $this->methods->installedPlugins($pluginKeys);
        $answers = [];
        foreach ($subscriptions as $subscription) {
            $person = $people[$subscription->person_id] ?? throw new \LogicException('A subscription\'s person is always on file.');
            $membership = $ownMemberships[$subscription->id];
            $detailsOf = $details[$subscription->id];
            $expectedOn = $expected[$subscription->id] ?? null;
            $savedAt = ($methods[$payers[$membership->id]->id] ?? null)?->saved_at;
            $canceledOn = $subscription->ended_at === null ? null : ($subscription->ended_on ?? $this->days->dayOf($subscription->ended_at));
            $paidThrough = $canceledOn === null ? null : $standings[$membership->id]->paidThrough();
            $plugin = $plugins[$subscription->plugin_id];
            $answers[] = new LegacySubscriptionResource(
                $subscription->publicId(),
                self::idOf($pluginIds[$subscription->plugin_id] ?? ''),
                $subscription->provider_reference,
                $subscription->payer_email,
                Reference::of($person),
                $membership->publicId(),
                $detailsOf->amount === null ? null : MoneyResource::of($detailsOf->amount),
                $detailsOf->intervalMonths,
                $subscription->status(),
                $this->lateAfter($expectedOn),
                $subscription->linked_by,
                $detailsOf->lastPaymentOn,
                $expectedOn,
                $subscription->ended_at,
                $savedAt === null ? null : $this->days->dayOf($savedAt),
                $canceledOn,
                $paidThrough === null ? null : MembershipDetails::addDays($paidThrough, 1),
                $plugin?->manifest->cancelUrl,
                $plugin?->manifest->cancelInstructions,
                $subscription->end_note,
            );
        }

        return $answers;
    }

    /**
     * Whether a subscription's payment is late now: the one rule, which its answer and a list kept to it
     * ask. Only an active subscription's payment can be late.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     */
    public function paymentLate(LegacySubscription $subscription): bool
    {
        return $subscription->status() === LegacySubscriptionStatus::Active && $this->lateAfter($this->notPaid->expectedOn($subscription));
    }

    /**
     * Whether a payment expected on a day is late today, past the setting's days.
     *
     * @param  ?string  $expected  The day it was expected, `Y-m-d`; null where none is expected.
     */
    private function lateAfter(?string $expected): bool
    {
        return $expected !== null && $this->days->today() > MembershipDetails::addDays($expected, $this->settings->integer(LegacySubscriptionSettings::LATE_DAYS));
    }

    /**
     * Each subscription that pays or paid for one of some memberships, ended ones included, the oldest
     * first, as the account's answer lists them.
     *
     * @param  list<int>  $membershipKeys  The memberships' row keys.
     * @return list<LegacySubscriptionResource>
     */
    public function forMemberships(array $membershipKeys): array
    {
        if ($membershipKeys === []) {
            return [];
        }

        return $this->many(array_values(LegacySubscription::query()->whereIn('membership_id', $membershipKeys)->orderBy('id')->get()->all()));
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
