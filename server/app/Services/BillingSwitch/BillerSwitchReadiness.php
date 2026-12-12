<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\BillingSwitch\SourceRenewal;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Billing\ChargeableMethods;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Services\Memberships\MembershipDays;
use App\Support\BillingSwitch\SwitchDetails;
use App\Support\Memberships\MembershipDetails;
use App\Support\Refusal;

/**
 * The one decider of whether a membership the import source bills can be switched to this system now
 * (docs/design.md MIG-14, MIG-7, MIG-16): the list of the move and the switch both ask it, and nothing
 * else decides it. For a set of memberships it reads, in a fixed number of statements however many there
 * are, what each switch is decided from ({@see getDetails()}), and from those it answers the refusals a switch
 * would meet, in this order ({@see refusals()}):
 *
 * - `sourceRecordStale`: the source has not brought it in the last 15 minutes. A switch is made only on
 *   the source's word as it stands now, so the membership is refreshed from the source first;
 * - `runInProgress`: a run of the source waits or runs now, and may still write it;
 * - `sourceStillRenews`: the source's record says it renews automatically, or says nothing about it, so
 *   nothing proves the renewal there was stopped and both systems could charge it;
 * - `noSavedMethod`: its payer, a household's payer for a household's membership, holds no saved method
 *   that can be charged now, unless it renews by invoice, a subscription its payment company runs itself
 *   holds its renewal, or the admin gives a reason (MIG-7);
 * - `invalidArgument` naming `membership`: it has no paid span with a last day, so no billing day can be
 *   counted from the day after it.
 *
 * It writes nothing.
 */
final readonly class BillerSwitchReadiness
{
    /** How long a refresh from the source stands for a switch, in seconds. */
    public const int FRESH_SECONDS = 900;

    /**
     * @param  MembershipStatuses  $statuses  Each membership's paid spans.
     * @param  SourceStatuses  $sources  What the import source says of each.
     * @param  ChargeableMethods  $methods  Who holds a saved method that can be charged now.
     * @param  RenewalsByInvoice  $byInvoice  Which renew by invoice.
     * @param  LegacySubscriptions  $subscriptions  Which a subscription at a payment company holds.
     * @param  MembershipDays  $days  Now.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private SourceStatuses $sources,
        private ChargeableMethods $methods,
        private RenewalsByInvoice $byInvoice,
        private LegacySubscriptions $subscriptions,
        private MembershipDays $days,
    ) {}

    /**
     * What a switch of each membership is decided from, by its row key, in the order given.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, SwitchDetails>
     *
     * @throws \LogicException When a membership's household or payer is not on file, which neither ever leaves.
     */
    public function getDetails(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $householdPayers = Household::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (Membership $membership): ?int => $membership->household_id, $memberships)))))->pluck('payer_person_id', 'id')->all();
        $payerKeys = [];
        foreach ($memberships as $membership) {
            $payerKeys[$membership->id] = $membership->household_id === null ? $membership->payer_person_id : (int) ($householdPayers[$membership->household_id] ?? throw new \LogicException('A membership\'s household is always on file.'));
        }
        $people = Person::query()->whereKey(array_values(array_unique($payerKeys)))->get()->keyBy('id')->all();
        $payers = [];
        foreach ($payerKeys as $membershipId => $payerKey) {
            $payers[$membershipId] = $people[$payerKey] ?? throw new \LogicException('A membership\'s payer is always on file.');
        }
        $spans = $this->statuses->getDetailsByMembership($memberships);
        $sources = $this->sources->of($memberships, $payers);
        $saved = array_fill_keys(array_map(intval(...), $this->methods->holders()->whereIn('person_id', array_values(array_unique($payerKeys)))->pluck('person_id')->all()), true);
        $byInvoice = array_fill_keys($this->byInvoice->byInvoiceOf($memberships), true);
        $held = array_fill_keys($this->subscriptions->heldAmong(array_map(static fn (Membership $membership): int => $membership->id, $memberships)), true);
        $details = [];
        foreach ($memberships as $membership) {
            $own = $spans[$membership->id];
            $details[$membership->id] = new SwitchDetails(
                $membership,
                $payers[$membership->id],
                $own->paidThrough(),
                self::hasLastPaidDay($own),
                $sources[$membership->id],
                isset($saved[$payerKeys[$membership->id]]),
                isset($byInvoice[$membership->public_id]),
                isset($held[$membership->id]),
            );
        }

        return $details;
    }

    /**
     * The refusals a switch of one membership to this system would meet now, in order; empty where it is
     * ready.
     *
     * @param  SwitchDetails  $details  What it is decided from.
     * @param  ?string  $reason  Why the admin switches it, where they give a reason; null for none.
     * @return list<Refusal>
     */
    public function refusals(SwitchDetails $details, ?string $reason): array
    {
        $refusals = [];
        $brought = $details->source->lastBroughtAt;
        if ($brought === null || $brought->getTimestamp() < $this->days->now()->getTimestamp() - self::FRESH_SECONDS) {
            $refusals[] = new Refusal(
                RefusalCode::SourceRecordStale,
                'You can\'t switch this membership until it has been refreshed from the source in the last 15 minutes.',
                'The import source has not brought the membership in the last 15 minutes; a switch is made on its word as it stands now (MIG-14).',
            );
        }
        if ($details->source->runInProgress) {
            $refusals[] = new Refusal(
                RefusalCode::RunInProgress,
                'You can\'t switch this membership while an import from the source is running. Try again when it is done.',
                'A run of the import source that leads to the membership waits or runs now.',
            );
        }
        if ($details->source->renewal !== SourceRenewal::ByHand) {
            $refusals[] = new Refusal(
                RefusalCode::SourceStillRenews,
                'You can\'t switch this membership while the source still renews it automatically. Stop the automatic renewal there, then refresh it.',
                'The source\'s record of the membership says it renews automatically, or says nothing about it (MIG-14).',
            );
        }
        if (! $details->savedMethod && ! $details->renewsByInvoice && ! $details->legacyHeld && ($reason === null || trim($reason) === '')) {
            $refusals[] = new Refusal(
                RefusalCode::NoSavedMethod,
                'You can\'t switch this membership until the payer saves a card here, or you give a reason.',
                'The payer holds no saved method that can be charged now, the membership does not renew by invoice, no legacy subscription holds it, and no reason was given (MIG-7).',
            );
        }
        if (! $details->hasLastPaidDay) {
            $message = 'You can\'t switch this membership until the source gives the last day it is paid through. Set it there, then refresh it.';
            $refusals[] = new Refusal(
                RefusalCode::InvalidArgument,
                $message,
                'A membership handed over from the import source has a paid span with a last day, and the billing day is the day after it.',
                ['membership' => $message],
            );
        }

        return $refusals;
    }

    /**
     * Whether a membership has a paid span and every one of them has a last day.
     *
     * @param  MembershipDetails  $details  Its facts.
     */
    private static function hasLastPaidDay(MembershipDetails $details): bool
    {
        if ($details->spans === []) {
            return false;
        }
        foreach ($details->spans as $span) {
            if ($span->paidThrough === null) {
                return false;
            }
        }

        return true;
    }
}
