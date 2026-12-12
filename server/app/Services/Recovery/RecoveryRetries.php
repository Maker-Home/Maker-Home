<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Ledger\Ledger;
use App\Services\Payments\Charger;
use App\Services\Payments\CreditFirstCharges;
use App\Support\ActedBy;
use App\Support\Payments\ChargeOrder;
use App\Support\Recovery\RecoveryRetryKeys;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The retries of a case's charge (docs/design.md PAY-9, PAY-21, PAY-26, PAY-34, D63): the one place the
 * recovery part orders a charge, always of the payer's own saved method, through {@see Charger}, under an
 * origin key made from the case and what the retry is for ({@see RecoveryRetryKeys}), so a retry ordered
 * twice is one charge, and a retry of lines that a charge not yet settled already pays answers that
 * charge.
 *
 * Three things retry a case. The schedule, on the days the setting gives after the case opened, while its
 * latest failure may work later; a missed day is passed over for the latest that has come. A method that
 * becomes the payer's saved one, at once, for every open case of that payer and only that payer, each case
 * its own order, so each thing is put right apart (PAY-9, PAY-34). And an admin, by hand, once after each
 * charge of the case, recorded under the admin: whether the caller may charge the payer's method is the
 * operation's to ask, before this is called (PAY-19, R323). No key ever orders one, and nothing here asks
 * a plugin: the worker carries each charge out.
 *
 * A retry's outcome is told back to {@see followUp()}: one that succeeded announces the case recovered
 * where its lines are paid; one that failed or was dropped opens no case and changes nothing, since where
 * the case stands is worked out from its charges.
 *
 * Every retry spends the payer's credit first, by the rule every charge spends it by
 * ({@see CreditFirstCharges}): the lines that still owe are paid from the credit as far as it goes, and the
 * method is charged the rest. Where the credit pays them all, nothing is charged and the case is announced
 * recovered at once. The payer's ledger lock is taken before the household's row that says who pays now.
 */
final readonly class RecoveryRetries
{
    /** What a retry says on the payer's statement. */
    public const string DESCRIPTION = 'Overdue payment';

    /**
     * @param  ConnectionResolverInterface  $connections  The transactions the schedule's retries are ordered in. Its default connection is asked at each call.
     * @param  RecoveryReader  $reader  Where each case stands, and its lines.
     * @param  CreditFirstCharges  $charges  Spends the payer's credit first and orders the charge of what is left.
     * @param  RecoveryMoments  $moments  Announces a case recovered.
     * @param  RecoveryAnnouncements  $announcements  The claim that a retry day of a case was asked.
     * @param  ClockInterface  $clock  When a day is asked.
     * @param  LoggerInterface  $log  The log.
     * @param  Ledger  $ledger  The payer's payment-methods lock, taken in the ledger's one order.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RecoveryReader $reader,
        private CreditFirstCharges $charges,
        private RecoveryMoments $moments,
        private RecoveryAnnouncements $announcements,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private Ledger $ledger,
    ) {}

    /**
     * Retry a case's charge by an admin's hand, of the payer's own saved method, inside the caller's
     * transaction: one retry after each charge of the case, so the same press made twice is one charge.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  Person  $orderedBy  The admin who orders it, named on the charge.
     * @return Charge|Refusal|null The charge; null where the payer's credit paid what the case owes, so
     *                             nothing was charged; a refusal with code `caseNotOpen` for a case that is
     *                             recovered or ended, or any refusal of {@see Charger::chargeSavedPaymentMethod()}:
     *                             `noSavedMethod` among them.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function retryByHand(RecoveryCase $case, Person $orderedBy): Charge|Refusal|null
    {
        $charges = $this->reader->chargesOf($case);
        $last = $charges === [] ? null : $charges[count($charges) - 1]->public_id;

        return $this->order($case, RecoveryRetryKeys::byHand($case->public_id, $last), $orderedBy);
    }

    /**
     * Order each retry the schedule owes now: of each case that is open, held by no admin, whose latest
     * failure may work later, with no charge under way, the latest retry day that has come and was not
     * tried. Each day of a case is asked once, by a claim made in the transaction that orders it, so a day
     * the charger refuses is not asked again every hour. Each in a transaction of its own, so one that
     * fails leaves the rest.
     *
     * @return int How many retries were ordered.
     */
    public function retryDue(): int
    {
        $ordered = 0;
        $after = 0;
        do {
            $batch = $this->reader->casesAfter($after, 200, $this->moments->overCases());
            foreach ($batch as $case) {
                $after = $case->id;
                $charges = $this->reader->chargesOf($case);
                $day = $this->reader->retryDayDue($case, $charges);
                if ($day === null || ! $this->reader->retriedBySchedule($case, $charges) || $this->reader->hasChargeUnderWay($charges) || ! $this->reader->isFollowedUp($case)) {
                    continue;
                }
                $moment = RecoveryAnnouncements::RETRY_ASKED.$day;
                if ($this->announcements->was($case->public_id, $moment)) {
                    continue;
                }
                $charge = $this->connections->connection()->transaction(fn (): Charge|Refusal|bool|null => $this->announcements->claim($case->public_id, $moment, $this->clock->now())
                    ? $this->order($case, RecoveryRetryKeys::onDay($case->public_id, $day), null)
                    : false);
                if ($charge === false || $charge === null) {
                    continue;
                }
                if ($charge instanceof Charge) {
                    $ordered++;
                } elseif ($charge instanceof Refusal) {
                    $this->log->info('A scheduled retry of a case was not ordered', ['recoveryCaseId' => $case->public_id, 'day' => $day, 'code' => $charge->code->value]);
                }
            }
        } while (count($batch) === 200);

        return $ordered;
    }

    /**
     * Retry every open case of the person whose saved method this now is, each as its own order, inside
     * the transaction that made it the saved one (PAY-9, PAY-34). A case held by an admin is retried too,
     * since the member acted. A retry the charger refuses is left, and the case goes on.
     *
     * @param  PaymentMethod  $method  The method now saved.
     */
    public function onSavedMethod(PaymentMethod $method): void
    {
        foreach ($this->reader->openCasesOf($method->person_id) as $case) {
            $charge = $this->order($case, RecoveryRetryKeys::onSavedMethod($case->public_id, $method->public_id), null);
            if ($charge instanceof Refusal) {
                $this->log->info('A case was not retried on a method saved now', ['recoveryCaseId' => $case->public_id, 'code' => $charge->code->value]);
            }
        }
    }

    /**
     * What follows a retry's outcome, in the transaction that records it: a case whose lines are now paid
     * is announced recovered.
     *
     * @param  Charge  $charge  The retry, settled.
     */
    public function followUp(Charge $charge): void
    {
        $caseId = RecoveryRetryKeys::caseOf($charge->origin_key);
        $case = $caseId === null ? null : $this->reader->find($caseId);
        if ($case === null) {
            return;
        }
        if ($charge->state === PaymentsChargeState::Succeeded) {
            $this->moments->announceOver($case);
        }
        $this->log->info('A retry of a case was settled', ['recoveryCaseId' => $case->public_id, 'chargeId' => $charge->public_id, 'state' => $charge->state->value]);
    }

    /**
     * Order one retry of a case's lines that still owe, of the saved method of who pays for the case now:
     * a household's present payer for a case of a household's membership. Their credit is spent on the lines
     * first, and the method is charged the rest; where the credit pays them all, no charge is ordered and the
     * case is announced recovered.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  string  $originKey  What the retry is for.
     * @param  ?Person  $orderedBy  The admin who orders it; null for the system.
     * @return Charge|Refusal|null The charge; null where the credit paid the lines; a refusal with code
     *                             `caseNotOpen`, or one of the charger's or the spender's.
     */
    private function order(RecoveryCase $case, string $originKey, ?Person $orderedBy): Charge|Refusal|null
    {
        if (! $this->reader->standing($case)->isOpen()) {
            return new Refusal(RefusalCode::CaseNotOpen, 'This payment problem is no longer open, so it is not tried again.', 'The case is recovered or ended.');
        }
        $lines = $this->reader->linesOf($case);
        $owed = $this->reader->owedOf($lines);
        $owing = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => ($owed[$line->id] ?? 0) > 0));
        // The payer's payment-methods lock first, then their ledger lock as the credit to spend is read, then
        // the household's row: the ledger's one order. A payer changed between the two is locked as the
        // order takes them.
        $this->ledger->lockToCharge($case->presentPayerKey());
        $first = $this->charges->toApply($this->reader->payerOf($case), $owing);
        if ($first instanceof Refusal) {
            return $first;
        }
        // Who pays now, read under the household's lock, so a change of its payer meanwhile waits (D218).
        $paid = $this->charges->charge(new ChargeOrder($this->reader->lockedPayerOf($case), $owing, PaymentsChargeOrigin::RecoveryRetry, self::DESCRIPTION, false, $originKey, $orderedBy === null ? null : ActedBy::person($orderedBy)));
        if ($paid instanceof Refusal) {
            return $paid;
        }
        if ($paid->charge === null) {
            $this->log->info('A case was paid from the payer\'s credit', ['recoveryCaseId' => $case->public_id, 'credit' => $paid->creditApplied]);
            $this->moments->announceOver($case);

            return null;
        }
        $this->log->info('A case was retried', ['recoveryCaseId' => $case->public_id, 'chargeId' => $paid->charge->public_id, 'credit' => $paid->creditApplied]);

        return $paid->charge;
    }
}
