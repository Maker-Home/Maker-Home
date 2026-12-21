<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Billing\MembershipDueItems;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Memberships\MembershipDetails;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The notice of a first term that started after a program (docs/design.md MEM-24, NTF-3): sent to the payer of
 * the membership when `membership.firstTermStarted` is announced, with the day the term started, the day it is
 * paid through and the day it is next charged, free months counted, or next invoiced where it renews by invoice. It may not be switched off, since it is
 * about the payer's own money and says the day they are charged from now on. The hook is announced once for a
 * membership, and the notifier tells nobody twice for one hook, so the payer is told once.
 */
final readonly class FirstTermNotices implements NotificationReceivers
{
    /** The notice of a first term started. */
    public const string STARTED = 'membership.firstTermStarted';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'term' => 'month', 'startsOn' => 'the day it started', 'paidThrough' => 'the last day paid for', 'nextDueOn' => 'the day of the next charge', 'nextBy' => 'charge'];

    /**
     * @param  HouseholdRepository  $households  A household's payer.
     * @param  PersonOfHook  $person  The payer's addresses.
     * @param  NoticeValues  $values  The organization's name.
     * @param  MembershipPlans  $plans  The plan the membership is on.
     * @param  MembershipDueItems  $dues  The day it is next charged, free months counted.
     * @param  RenewalsByInvoice  $byInvoice  Whether it renews by invoice rather than a charge.
     */
    public function __construct(
        private HouseholdRepository $households,
        private PersonOfHook $person,
        private NoticeValues $values,
        private MembershipPlans $plans,
        private MembershipDueItems $dues,
        private RenewalsByInvoice $byInvoice,
    ) {}

    /**
     * The one notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $body = 'Hello {name}. Your first {term} with {organization} started on {startsOn}. You are paid through {paidThrough}, and your next {nextBy} is on {nextDueOn}.';

        return [
            new NotificationEntry(
                key: self::STARTED,
                hook: HookName::MembershipFirstTermStarted,
                receivers: self::class,
                audience: Audience::Person,
                group: NotificationGroup::MembershipAndAccount,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('Your first {term} with {organization} has started', $body), Wording::short($body)],
                samples: self::SAMPLES,
            ),
        ];
    }

    /**
     * The payer of the membership the hook names, at every address they have; none where it is gone.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $membershipId = $hook->ids['membershipId'] ?? null;
        $membership = $membershipId === null ? null : Membership::query()->where('public_id', $membershipId)->first();
        $plan = $membership === null ? null : $this->plans->now($membership);
        $startsOn = $hook->details['startsOn'] ?? null;
        $paidThrough = $hook->details['paidThrough'] ?? null;
        if ($membership === null || $plan === null || ! is_string($startsOn) || ! is_string($paidThrough)) {
            return [];
        }
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $payer = $household === null ? Person::query()->whereKey($membership->payer_person_id)->first() : $this->households->getPayer($household);
        if ($payer === null || $payer->merged_into_person_id !== null) {
            return [];
        }

        return $this->person->of($payer, [
            ...$this->values->of($payer, $hook),
            'term' => $plan->term->word(),
            'startsOn' => $startsOn,
            'paidThrough' => $paidThrough,
            'nextDueOn' => $this->dues->nextChargedOf($membership) ?? MembershipDetails::addDays($paidThrough, 1),
            'nextBy' => $this->byInvoice->renewsByInvoice($membership) ? 'invoice' : 'charge',
        ]);
    }
}
