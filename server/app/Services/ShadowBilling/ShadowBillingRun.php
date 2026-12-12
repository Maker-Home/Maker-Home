<?php

declare(strict_types=1);

namespace App\Services\ShadowBilling;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\MembershipDueItems;
use App\Services\Memberships\MembershipDays;
use App\Support\Ledger\DueItem;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Shadow billing's daily work (docs/design.md MIG-15, P5): it asks the billing schedule, the one decider
 * of what falls due, what is due today for what the import source bills, prices each membership's term as
 * the schedule would on the day it fell due, and writes a shadow charge for it. It raises no invoice,
 * orders no charge, calls no plugin and tells nobody. What the schedule holds back, a membership under a
 * renewal hold among it (a legacy subscription's included), is not due, so it is left out; so is every
 * service holding, since only membership terms are compared. A term already written is written once, so a
 * second run writes nothing, and a day the job missed is written by its next run, since the schedule
 * answers a term from the day it fell due until the source renews it.
 */
final readonly class ShadowBillingRun
{
    /**
     * @param  BillingSchedule  $schedule  What falls due, for the import source's memberships.
     * @param  PriceQuotes  $quotes  Prices each term.
     * @param  MembershipRepository  $memberships  The memberships due.
     * @param  MembershipDueItems  $dueItems  The plan each term is billed at.
     * @param  ShadowCharges  $charges  Writes each charge.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private BillingSchedule $schedule,
        private PriceQuotes $quotes,
        private MembershipRepository $memberships,
        private MembershipDueItems $dueItems,
        private ShadowCharges $charges,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Write a shadow charge for each membership term the source bills that is due today, or fell due
     * before it and has not been renewed there.
     *
     * @return array{written: int, refused: int} How many charges were written now, and how many payers'
     *                                           terms could not be priced and wait for the next run.
     */
    public function work(): array
    {
        $today = $this->days->today();
        $written = 0;
        $refused = 0;
        foreach ($this->schedule->payersDue($today, MembershipBiller::ImportSource) as $payerId) {
            $payer = Person::query()->where('public_id', $payerId)->first();
            if ($payer === null) {
                continue;
            }
            $terms = array_values(array_filter(
                $this->schedule->itemsDue($payerId, $today, MembershipBiller::ImportSource),
                static fn (DueItem $item): bool => $item->type === InvoiceLineType::MembershipTerm && $item->term !== null,
            ));
            foreach (self::byDay($terms) as $onDay => $items) {
                $priced = $this->quotes->quote(new PriceRequest($items, $onDay, $payerId));
                if ($priced instanceof Refusal) {
                    $refused++;
                    $this->log->warning('A shadow charge could not be priced', ['payerPersonId' => $payerId, 'onDay' => $onDay, 'code' => $priced->code->value]);

                    continue;
                }
                foreach ($priced as $line) {
                    $membership = $this->memberships->find($line->item->forId);
                    if (! $membership instanceof Membership) {
                        continue;
                    }
                    if ($this->charges->write($membership, $payer, $this->dueItems->planFor($membership, $onDay), $onDay, $line)) {
                        $written++;
                    }
                }
            }
        }
        $this->log->info('Shadow billing worked', ['onDay' => $today, 'written' => $written, 'refused' => $refused]);

        return ['written' => $written, 'refused' => $refused];
    }

    /**
     * The terms grouped by the day each fell due, its first day.
     *
     * @param  list<DueItem>  $terms  The terms, each with its days.
     * @return array<string, list<DueItem>>
     */
    private static function byDay(array $terms): array
    {
        $byDay = [];
        foreach ($terms as $term) {
            $byDay[$term->term->startsOn ?? ''][] = $term;
        }
        ksort($byDay);

        return $byDay;
    }
}
