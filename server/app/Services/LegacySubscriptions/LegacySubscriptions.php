<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NamedLock;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\LegacySubscriptions\HeldPaymentReason;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\People\ContactPointType;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Models\Memberships\Membership;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\LegacySubscriptions\LegacySubscriptionDetails;
use App\Support\Memberships\Money;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * The legacy subscriptions on record (PAY-53, PAY-55, INT-16): each found by its plugin and the payment
 * company's own id for it, or, where none has that id, by the payer's email address when exactly one person
 * is known by it (MIG-3).
 *
 * A match by email keeps the company's id on the record, marked as linked by email, so the next notice
 * matches directly, and the audit trail has it. A subscription an import source names for a person is
 * recorded as linked by the import and kept up to date with the source (MIG-36).
 */
final readonly class LegacySubscriptions
{
    /** How long a match waits for another match of the same person, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  MembershipStatuses  $statuses  The membership in force that covers a person.
     * @param  MembershipDays  $days  Now, and the day of a moment, in the organization's days.
     * @param  NamedLock  $locks  Each person's lock while a subscription is linked to them.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private MembershipDays $days,
        private NamedLock $locks,
        private LoggerInterface $log,
    ) {}

    /**
     * The subscription a plugin's payment company names by its own id, locked for the transaction; null
     * where none on record has it.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $providerReference  The payment company's own id for it.
     */
    public function byReference(int $pluginKey, string $providerReference): ?LegacySubscription
    {
        return LegacySubscription::query()->where('plugin_id', $pluginKey)->where('provider_reference', $providerReference)->lockForUpdate()->first();
    }

    /**
     * Link a subscription no record has the id of by the payer's email address (PAY-55): where
     * exactly one person is known by it, the subscription the import brought for them with no id yet takes
     * the id, and otherwise a record is made for the membership in force that covers them. Either is linked
     * by email. Must be called inside a transaction.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $providerReference  The payment company's own id for the subscription.
     * @param  ?string  $payerEmail  The payer's email address at the payment company; null where the notice gives none.
     * @return LegacySubscription|HeldPaymentReason The subscription linked, or why the payment is held.
     *
     * @throws \RuntimeException When the person's lock is not given in time: the call is tried again.
     */
    public function linkByEmail(int $pluginKey, string $providerReference, ?string $payerEmail): LegacySubscription|HeldPaymentReason
    {
        if ($payerEmail === null || trim($payerEmail) === '') {
            return HeldPaymentReason::MatchesNobody;
        }
        $people = $this->peopleKnownBy($pluginKey, $payerEmail);
        if ($people === []) {
            return HeldPaymentReason::MatchesNobody;
        }
        if (count($people) > 1) {
            return HeldPaymentReason::MatchesSeveral;
        }
        if (! $this->locks->acquireForTransaction(self::personLock($people[0]), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another subscription was being linked to the same person past the wait.');
        }
        $person = Person::query()->whereKey($people[0])->whereNull('merged_into_person_id')->first();
        if ($person === null) {
            return HeldPaymentReason::MatchesNobody;
        }
        $brought = LegacySubscription::query()->where('plugin_id', $pluginKey)->where('person_id', $person->id)->where('linked_by', LegacySubscriptionLinkedBy::Import->value)
            ->whereNull('provider_reference')->whereNull('ended_at')->whereRaw('lower(payer_email) = lower(?)', [$payerEmail])->orderBy('id')->lockForUpdate()->first();
        if ($brought !== null) {
            $brought->fill(['provider_reference' => $providerReference, 'linked_by' => LegacySubscriptionLinkedBy::Email]);
            $brought->save();
            $this->log->info('A legacy subscription the import brought was matched by its payer\'s email address', ['legacySubscriptionId' => $brought->public_id]);

            return $brought;
        }
        $membership = $this->inForceFor($person);
        if ($membership === null) {
            return HeldPaymentReason::NoMembershipInForce;
        }
        $made = new LegacySubscription([
            'plugin_id' => $pluginKey,
            'provider_reference' => $providerReference,
            'payer_email' => $payerEmail,
            'person_id' => $person->id,
            'membership_id' => $membership->id,
            'amount' => null,
            'currency' => null,
            'interval_months' => null,
            'linked_by' => LegacySubscriptionLinkedBy::Email,
            'ended_at' => null,
        ]);
        $made->save();
        $this->log->info('A legacy subscription was linked to its member by the payer\'s email address', ['legacySubscriptionId' => $made->public_id, 'membershipId' => $membership->public_id]);

        return $made;
    }

    /**
     * The membership a subscription pays for, while it is in force: not ended. Null once it has ended.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     */
    public function membershipInForce(LegacySubscription $subscription): ?Membership
    {
        $membership = Membership::query()->whereKey($subscription->membership_id)->first();

        return $membership !== null && $this->statuses->getMembershipStatusAt($membership, $this->days->now()) !== MembershipStatus::Ended ? $membership : null;
    }

    /**
     * The membership in force that covers a person, which a subscription made for them pays for; null for
     * none.
     *
     * @param  Person  $person  The person.
     */
    public function membershipCovering(Person $person): ?Membership
    {
        return $this->inForceFor($person);
    }

    /**
     * Record the subscription an import source names for a person (MIG-36), linked by the import, with
     * the company's id and the payer's email address the source holds. Must be called inside a
     * transaction that holds the person's lock ({@see personLock()}), where no subscription of the plugin
     * has the id.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  Person  $person  The person it pays for.
     * @param  Membership  $membership  The membership it pays for.
     * @param  string  $providerReference  The payment company's own id for it.
     * @param  ?string  $payerEmail  The payer's email address at the company; null where the source holds none.
     */
    public function recordFromImport(int $pluginKey, Person $person, Membership $membership, string $providerReference, ?string $payerEmail): LegacySubscription
    {
        $made = new LegacySubscription([
            'plugin_id' => $pluginKey,
            'provider_reference' => $providerReference,
            'payer_email' => $payerEmail,
            'person_id' => $person->id,
            'membership_id' => $membership->id,
            'amount' => null,
            'currency' => null,
            'interval_months' => null,
            'linked_by' => LegacySubscriptionLinkedBy::Import,
            'ended_at' => null,
        ]);
        $made->save();

        return $made;
    }

    /**
     * Bring a subscription the import made up to date with its source: the payer's email address follows
     * the source's. One linked another way, or ended, is left as it is. Must be called inside a
     * transaction.
     *
     * @param  LegacySubscription  $subscription  The subscription, locked.
     * @param  ?string  $payerEmail  The payer's email address the source holds now; null for none.
     * @return bool Whether anything was written.
     */
    public function followImport(LegacySubscription $subscription, ?string $payerEmail): bool
    {
        if ($subscription->linked_by !== LegacySubscriptionLinkedBy::Import || $subscription->status() !== LegacySubscriptionStatus::Active) {
            return false;
        }
        $subscription->payer_email = $payerEmail;
        if (! $subscription->isDirty()) {
            return false;
        }
        $subscription->save();

        return true;
    }

    /**
     * Whether a subscription is a second one of its membership: another, made before it, still pays for the
     * same membership, not ended (PAY-59, MIG-14).
     *
     * @param  LegacySubscription  $subscription  The subscription.
     */
    public function isSecond(LegacySubscription $subscription): bool
    {
        return LegacySubscription::query()->where('membership_id', $subscription->membership_id)->where('id', '<', $subscription->id)
            ->whereNull('ended_at')->exists();
    }

    /**
     * The subscription that holds a membership's renewal here: the first made of those that pay for it and
     * have not ended; null for none.
     *
     * @param  Membership  $membership  The membership.
     */
    public function holding(Membership $membership): ?LegacySubscription
    {
        return $this->holdingQuery()->where('membership_id', $membership->id)->orderBy('id')->first();
    }

    /**
     * Of some memberships, the row keys of those whose renewal here a subscription holds, as
     * {@see holding()} reads one, in one statement.
     *
     * @param  list<int>  $membershipIds  The memberships' row keys.
     * @return list<int>
     */
    public function heldAmong(array $membershipIds): array
    {
        if ($membershipIds === []) {
            return [];
        }

        return array_values(array_map(intval(...), $this->holdingQuery()->whereIn('membership_id', $membershipIds)->distinct()->pluck('membership_id')->all()));
    }

    /**
     * The subscriptions that hold a renewal: those that pay for a membership and have not ended.
     *
     * @return Builder<LegacySubscription>
     */
    private function holdingQuery(): Builder
    {
        return LegacySubscription::query()->whereNotNull('membership_id')->whereNull('ended_at');
    }

    /**
     * What a subscription's history says of it now (INT-16): the amount and interval of the newest report
     * that gives each, by the payment company's own time, or those it was made with; and the day of its
     * newest payment received.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     */
    public function getDetails(LegacySubscription $subscription): LegacySubscriptionDetails
    {
        return $this->getDetailsOf([$subscription])[$subscription->id];
    }

    /**
     * What each of some subscriptions' history says of it now, as {@see getDetails()} answers one: the newest
     * report that gives an amount, an interval and a payment received read once for them all.
     *
     * @param  list<LegacySubscription>  $subscriptions  The subscriptions.
     * @return array<int, LegacySubscriptionDetails> By the subscriptions' row keys.
     */
    public function getDetailsOf(array $subscriptions): array
    {
        $reported = array_values(array_filter($subscriptions, static fn (LegacySubscription $subscription): bool => $subscription->provider_reference !== null));
        $newest = static function (\Closure $kept) use ($reported): array {
            if ($reported === []) {
                return [];
            }
            $query = LegacySubscriptionReport::query()
                ->whereIn('plugin_id', array_values(array_unique(array_map(static fn (LegacySubscription $subscription): int => $subscription->plugin_id, $reported))))
                ->whereIn('subscription_reference', array_values(array_unique(array_map(static fn (LegacySubscription $subscription): string => (string) $subscription->provider_reference, $reported))));
            $rows = [];
            // The newest of each subscription's history, by the payment company's own time.
            foreach ($kept($query)->selectRaw('distinct on (plugin_id, subscription_reference) *')->orderBy('plugin_id')->orderBy('subscription_reference')->orderByDesc('reported_at')->orderByDesc('id')->get() as $report) {
                $rows[$report->plugin_id.':'.$report->subscription_reference] = $report;
            }

            return $rows;
        };
        $amounts = $newest(static fn (Builder $history): Builder => $history->whereNotNull('amount'));
        $intervals = $newest(static fn (Builder $history): Builder => $history->whereNotNull('interval_months'));
        $payments = $newest(static fn (Builder $history): Builder => $history->where('type', SubscriptionReportType::PaymentReceived->value));
        $details = [];
        foreach ($subscriptions as $subscription) {
            $made = $subscription->amount !== null && $subscription->currency !== null ? new Money($subscription->amount, $subscription->currency) : null;
            if ($subscription->provider_reference === null) {
                $details[$subscription->id] = new LegacySubscriptionDetails($made, $subscription->interval_months, null);

                continue;
            }
            $key = $subscription->plugin_id.':'.$subscription->provider_reference;
            $amount = $amounts[$key] ?? null;
            $interval = $intervals[$key] ?? null;
            $payment = $payments[$key] ?? null;
            $details[$subscription->id] = new LegacySubscriptionDetails(
                $amount !== null && $amount->amount !== null && $amount->currency !== null ? new Money($amount->amount, $amount->currency) : $made,
                $interval->interval_months ?? $subscription->interval_months,
                $payment === null ? null : $this->days->dayOf($payment->reported_at),
            );
        }

        return $details;
    }

    /**
     * Whether a payment of a subscription is on record that the payment company says it took after a
     * moment (INT-16): a failure or an end older than such a payment changes nothing.
     *
     * @param  LegacySubscription  $subscription  The subscription, with the company's id for it.
     * @param  \DateTimeInterface  $at  The moment, by the payment company's own time.
     */
    public function paidAfter(LegacySubscription $subscription, \DateTimeInterface $at): bool
    {
        return $subscription->provider_reference !== null && LegacySubscriptionReport::query()
            ->where('plugin_id', $subscription->plugin_id)->where('subscription_reference', $subscription->provider_reference)
            ->where('type', SubscriptionReportType::PaymentReceived->value)->where('reported_at', '>', $at)->exists();
    }

    /**
     * The name of the lock a person is linked under.
     *
     * @param  int  $personKey  The person's row key.
     */
    public static function personLock(int $personKey): string
    {
        return 'legacySubscription.person.'.$personKey;
    }

    /**
     * The people an email address is known to belong to (MIG-3): those who sign in with it, and those the
     * import brought a subscription of this plugin for with it as the payer's address. An address a person
     * typed for their own messages matches nobody, confirmed or not.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $email  The address.
     * @return list<int> The people's row keys, each once, in order.
     */
    private function peopleKnownBy(int $pluginKey, string $email): array
    {
        $signIn = ContactPoint::query()->where('type', ContactPointType::Email->value)->where('for_sign_in', true)->whereRaw('lower(value) = lower(?)', [$email])
            ->whereIn('person_id', Person::query()->select('id')->whereNull('merged_into_person_id'))->pluck('person_id')->all();
        $brought = LegacySubscription::query()->where('plugin_id', $pluginKey)->where('linked_by', LegacySubscriptionLinkedBy::Import->value)->whereRaw('lower(payer_email) = lower(?)', [$email])
            ->whereIn('person_id', Person::query()->select('id')->whereNull('merged_into_person_id'))->pluck('person_id')->all();
        $people = array_values(array_unique(array_map(intval(...), [...$signIn, ...$brought])));
        sort($people);

        return $people;
    }

    /**
     * The membership in force that covers a person: the one their standing comes from, while it has not
     * ended; null for none.
     *
     * @param  Person  $person  The person.
     */
    private function inForceFor(Person $person): ?Membership
    {
        $status = $this->statuses->getStatusNow($person);
        $membership = $status->membership;
        if ($membership === null || $status->status === MembershipStatus::Ended) {
            return null;
        }

        return $this->statuses->getMembershipStatusAt($membership, $this->days->now()) === MembershipStatus::Ended ? null : $membership;
    }
}
