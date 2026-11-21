<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\NamedLock;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\Memberships\Standing;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\LegacySubscriptions\NewLegacySubscription;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * What an admin does to a legacy subscription by hand (docs/design.md PAY-53, PAY-55, PAY-56, R184): make
 * one, link one to another membership, or record that one ended at the payment company where no report said
 * so. No admin moves a member to a saved method: the move is the member's, and its read says where it stands
 * (PAY-59).
 *
 * Each runs inside the operation's transaction, under the lock a subscription's reports are taken under
 * where the company's id for it is known, so an admin's change and a report of the same subscription are
 * taken one after the other. A membership the body names is answered as one that does not exist where the
 * caller may not see its person's name (R129).
 */
final readonly class LegacySubscriptionChanges
{
    /** How long a change waits for a report of the same subscription, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  Memberships  $memberships  Finds a membership by its id.
     * @param  MembershipStandings  $standings  Whether a membership is in force.
     * @param  PermissionAnswer  $permissions  Whose name the caller may see.
     * @param  PluginRegistry  $registry  The payment plugins in use.
     * @param  LegacySubscriptionEnds  $ends  Acts on an end, as a report of one is acted on.
     * @param  NamedLock  $locks  Each subscription's lock.
     * @param  MembershipDays  $days  Now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private Memberships $memberships,
        private MembershipStandings $standings,
        private PermissionAnswer $permissions,
        private PluginRegistry $registry,
        private LegacySubscriptionEnds $ends,
        private NamedLock $locks,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Make a subscription by hand, linked by an admin, for a membership in force.
     *
     * @param  NewLegacySubscription  $new  What it is made with.
     * @param  Caller  $caller  Who makes it.
     * @return LegacySubscription|Refusal A refusal with code `unknownReference` for a plugin that is not a
     *                                    payment plugin in use that reports subscriptions, or a membership
     *                                    there is not or whose person the caller may not see;
     *                                    `membershipEnded` for one that has ended; `alreadyAssigned` where a
     *                                    subscription of that plugin has the company's id already;
     *                                    `unavailable` while a report of it holds it past the wait.
     */
    public function create(NewLegacySubscription $new, Caller $caller): LegacySubscription|Refusal
    {
        $plugin = null;
        foreach ($this->registry->ofCapability(Capability::PaymentInterface) as $installed) {
            if ($installed->id->value === $new->pluginId && $installed->can(PaymentAbility::ReportsSubscriptions) && $installed->recordId !== null) {
                $plugin = $installed;
            }
        }
        if ($plugin === null || $plugin->recordId === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That names no payment plugin in use that reports subscriptions.', 'pluginId names no payment plugin in use that reports subscriptions.', ['pluginId' => 'No payment plugin in use that reports subscriptions has this id.']);
        }
        $membership = $this->membershipFor($new->membershipId, $caller);
        if ($membership instanceof Refusal) {
            return $membership;
        }
        if ($new->companyReference !== null) {
            if (! $this->locks->takeForTransaction(LegacySubscriptionReportTaker::lockOf($plugin->recordId, $new->companyReference), self::LOCK_WAIT_SECONDS)) {
                return self::busy();
            }
            if (LegacySubscription::query()->where('plugin_id', $plugin->recordId)->where('company_reference', $new->companyReference)->exists()) {
                return new Refusal(RefusalCode::AlreadyAssigned, 'A subscription with this id at the payment company is on record already. Link that one to the membership instead.', 'A subscription of the plugin has the company reference.', ['companyReference' => 'On record already.']);
            }
        }
        $made = new LegacySubscription([
            'plugin_id' => $plugin->recordId,
            'company_reference' => $new->companyReference,
            'payer_email' => $new->payerEmail,
            'person_id' => $membership->person_id,
            'membership_id' => $membership->id,
            'amount' => $new->amount?->amount,
            'currency' => $new->amount?->currency,
            'interval_months' => $new->intervalMonths,
            'linked_by' => LegacySubscriptionLinkedBy::Admin,
            'ended_at' => null,
        ]);
        $made->save();
        $this->log->info('An admin made a legacy subscription', ['legacySubscriptionId' => $made->public_id, 'membershipId' => $membership->public_id]);

        return $made;
    }

    /**
     * Link a subscription to another membership, linked by an admin from then on; one that names the
     * membership already is answered as it is.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     * @param  string  $membershipId  The membership's public id.
     * @param  Caller  $caller  Who links it.
     * @return LegacySubscription|Refusal A refusal with code `unknownReference` for a membership there is
     *                                    not or whose person the caller may not see; `membershipEnded` for
     *                                    one that has ended; `unavailable` while a report of it holds it.
     */
    public function setMembership(LegacySubscription $subscription, string $membershipId, Caller $caller): LegacySubscription|Refusal
    {
        $membership = $this->membershipFor($membershipId, $caller);
        if ($membership instanceof Refusal) {
            return $membership;
        }
        $locked = $this->locked($subscription);
        if ($locked instanceof Refusal || $locked->membership_id === $membership->id) {
            return $locked;
        }
        $locked->fill(['membership_id' => $membership->id, 'person_id' => $membership->person_id, 'linked_by' => LegacySubscriptionLinkedBy::Admin]);
        $locked->save();
        $this->log->info('An admin linked a legacy subscription to another membership', ['legacySubscriptionId' => $locked->public_id, 'membershipId' => $membership->public_id]);

        return $locked;
    }

    /**
     * Record that a subscription ended at the payment company where no report said so, as a report of
     * it is acted on ({@see LegacySubscriptionEnds::endedByAdmin()}). One ended already is answered as it
     * is, and while the import source bills its membership a shadow row is written and it stays as it is.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     * @param  string  $day  The day it ended there, `Y-m-d`, today or before.
     * @param  string  $note  The admin's note.
     * @return LegacySubscription|Refusal A refusal with code `paidAfterEnd` where a payment the company took
     *                                    after that day is on record; `unavailable` while a report of it
     *                                    holds it past the wait.
     */
    public function end(LegacySubscription $subscription, string $day, string $note): LegacySubscription|Refusal
    {
        $locked = $this->locked($subscription);
        if ($locked instanceof Refusal) {
            return $locked;
        }
        $ended = $this->ends->endedByAdmin($locked, $day, $note);

        return $ended instanceof Refusal ? $ended : $locked;
    }

    /**
     * The subscription, read again under the lock its reports are taken under and with its row locked: what
     * each change takes before it writes, and what the check of its `If-Match` takes first (docs/design.md
     * API-26).
     *
     * @param  LegacySubscription  $subscription  The subscription.
     * @return LegacySubscription|Refusal A refusal with code `unavailable` while a report holds it past the wait.
     */
    public function locked(LegacySubscription $subscription): LegacySubscription|Refusal
    {
        if ($subscription->company_reference !== null && ! $this->locks->takeForTransaction(LegacySubscriptionReportTaker::lockOf($subscription->plugin_id, $subscription->company_reference), self::LOCK_WAIT_SECONDS)) {
            return self::busy();
        }

        return LegacySubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The membership a body names, in force, whose person the caller may see.
     *
     * @param  string  $membershipId  Its public id.
     * @param  Caller  $caller  Who asks.
     * @return Membership|Refusal A refusal with code `unknownReference` or `membershipEnded`.
     */
    public function membershipFor(string $membershipId, Caller $caller): Membership|Refusal
    {
        $membership = $this->memberships->find($membershipId);
        $person = $membership === null ? null : Person::query()->whereKey($membership->person_id)->first();
        if ($membership === null || $person === null || ! in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true)) {
            return new Refusal(RefusalCode::UnknownReference, 'That names no membership on record.', 'membershipId names no membership the caller may be given.', ['membershipId' => 'No membership has this id.']);
        }
        if ($this->standings->membershipAt($membership, $this->days->now()) === Standing::Ended) {
            return new Refusal(RefusalCode::MembershipEnded, 'This membership has ended, so no subscription pays for it now.', 'The membership has ended.', ['membershipId' => 'Ended.']);
        }

        return $membership;
    }

    /**
     * The refusal while a report of the same subscription holds it past the wait.
     */
    private static function busy(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'This subscription is being changed by a report of it now. Try again in a moment.', 'A report of the same subscription held its lock past the wait.');
    }
}
