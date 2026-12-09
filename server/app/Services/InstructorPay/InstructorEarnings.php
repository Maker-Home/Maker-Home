<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\InstructorPay\FlatPayPer;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\People\Person;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Reimbursements\ReimbursementRequests;
use App\Support\ActedBy;
use App\Support\InstructorPay\EarningFacts;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The one writer of what instructors earned and of the treasurer's approvals (docs/design.md INS-4,
 * INS-5, P7). Lines are only ever added.
 *
 * - When a class's attendance is submitted, each instructor it kept gets one `pay` line, worked out by
 *   {@see EarningFigures}, inside the submission's own transaction and under its lock of the class's row.
 * - Afterwards, when a fact the figures are worked from changes, the class is worked out again, under the
 *   same lock. For an instructor the treasurer has not set a figure for, where their figure differs from
 *   what their lines total, a `correction` line for the difference is added, naming their `pay` line and
 *   saying in a short reason what changed. For one the treasurer has set, the system adjusts the amount
 *   no more: where a changed fact moves the figure it works out, a `correction` line of nothing is added,
 *   waiting, whose reason says what changed, so it comes before the treasurer again. A second run
 *   adds nothing. A class that has no line yet, as one kept with none set and then set the one time, gets
 *   its `pay` lines then. No line the system works out takes an instructor's total below nothing.
 * - The treasurer approves a line, once: a second approval changes nothing. The treasurer sets the figure
 *   an instructor is to have for a class, with a reason: the class is worked out first, then one
 *   correction line for the difference from what their lines total, of nothing where it is the total,
 *   approved as it is made, with every line of theirs for the class that waits, so the lines approved
 *   come to the figure. An approval and a set both take the class's lock first, so they never write the
 *   same approval. The treasurer approves and sets their own lines as anyone's. An integration key given
 *   the permission approves and sets as the treasurer does, and the approval and the correction name the
 *   key as who did it (API-22): every write of who did it goes through {@see KeyColumns}.
 *
 * - A reimbursement request approved paid out writes one `reimbursement` line owed to its person, naming the
 *   class where the request does, for the amount approved, made and approved by who approved it, under the
 *   class's lock where there is one ({@see reimburse()}); a void of one not paid writes a
 *   second for the negated amount, naming the first and saying why ({@see voidReimbursement()}). A
 *   reimbursement line is not pay: what is worked out, and a figure the treasurer sets, read the `pay` and
 *   `correction` lines alone, so a reimbursement is never corrected away (PAY-76, PAY-77).
 *
 * Each act is audited as every record is. While the migration that adds the tables is pending, nothing is
 * worked out.
 */
final readonly class InstructorEarnings
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each act runs in. Its default connection is asked at each call.
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  EarningFigures  $figures  What each instructor of a class earned, as it stands.
     * @param  KeyColumns  $keyColumns  Writes who approved a line and who made one by hand.
     * @param  InstructorEarningReader  $reader  Whether a reimbursement line is paid.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PayArrangementTables $tables,
        private EarningFigures $figures,
        private KeyColumns $keyColumns,
        private InstructorEarningReader $reader,
    ) {}

    /**
     * Work out the `pay` line of each instructor a class kept, as its attendance is submitted: inside the
     * submission's transaction, the class's row locked by it. A class that has lines already gets none.
     *
     * @param  Event  $event  The class, its row locked.
     */
    public function atSubmission(Event $event): void
    {
        if (! $this->tables->earningsAreThere() || InstructorEarning::query()->where('event_id', $event->id)->whereIn('type', InstructorEarningType::pay())->exists()) {
            return;
        }
        $this->payLines($event, $this->figures->of($event));
    }

    /**
     * Work a submitted class out again from what stands, under its lock, and add each line that brings an
     * instructor's lines to their figure, or that brings a figure the treasurer set before them again. A
     * class not submitted, or not found, is left as it is.
     *
     * @param  string  $eventId  The class's public id.
     * @return int How many lines were added.
     */
    public function workOutAgain(string $eventId): int
    {
        if (! $this->tables->earningsAreThere()) {
            return 0;
        }

        return $this->connections->connection()->transaction(function () use ($eventId): int {
            $event = Event::query()->where('public_id', $eventId)->lockForUpdate()->first();
            if (! $event instanceof Event || $event->attendance_submitted_at === null) {
                return 0;
            }

            return $this->workOut($event);
        });
    }

    /**
     * Approve a line, once: a line approved already is left as it is. The class's row is locked first, as a
     * set locks it, where the line names one, and then the line's, so two approvals at once, or an approval beside a set, approve it
     * once.
     *
     * @param  InstructorEarning  $earning  The line.
     * @param  ActedBy  $by  Who approves it: a person or a key.
     * @return InstructorEarning The line.
     */
    public function approve(InstructorEarning $earning, ActedBy $by): InstructorEarning
    {
        return $this->connections->connection()->transaction(function () use ($earning, $by): InstructorEarning {
            if ($earning->event_id !== null) {
                Event::query()->whereKey($earning->event_id)->lockForUpdate()->firstOrFail();
            }
            $locked = InstructorEarning::query()->whereKey($earning->id)->lockForUpdate()->firstOrFail();
            if (! InstructorEarningApproval::query()->where('instructor_earning_id', $locked->id)->exists()) {
                new InstructorEarningApproval(['instructor_earning_id' => $locked->id, ...$this->approvedBy($by)])->save();
            }

            return $locked;
        });
    }

    /**
     * Set the figure an instructor is to have for a class, with a reason, under the class's lock. The class
     * is worked out again first, so a fact that came before the set is in the total the difference is
     * taken from. Then one correction line is written for the difference between the figure and what all
     * their lines of the class total, of nothing where the figure is the total, naming the line given, made
     * by the treasurer, and approved as it is made; and every line of theirs for the class that waits, of
     * any type of pay, is approved with it, since the treasurer has decided, so the lines approved total the
     * figure. A reimbursement line is not pay: the total and the lines approved leave it out (PAY-76). The line of nothing where the figure is the total is still written: it names who set the
     * figure, which is what stops the system adjusting it. From then on the system adjusts that
     * instructor's amount for the class no more.
     *
     * @param  InstructorEarning  $earning  A line of the instructor and the class.
     * @param  Money  $figure  What the instructor is to have for the class, at least nothing, in the line's currency.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who sets it: a person or a key.
     * @return InstructorEarning The correction.
     */
    public function correct(InstructorEarning $earning, Money $figure, string $reason, ActedBy $by): InstructorEarning
    {
        return $this->connections->connection()->transaction(function () use ($earning, $figure, $reason, $by): InstructorEarning {
            $event = Event::query()->whereKey($earning->event_id)->lockForUpdate()->firstOrFail();
            if ($event->attendance_submitted_at !== null) {
                $this->workOut($event);
            }
            $theirs = InstructorEarning::query()->where('event_id', $event->id)->where('person_id', $earning->person_id)->whereIn('type', InstructorEarningType::pay());
            $total = (int) (clone $theirs)->sum('amount');
            $waiting = array_values(array_map(intval(...), (clone $theirs)->whereNotIn('id', InstructorEarningApproval::query()->select('instructor_earning_id'))->orderBy('id')->pluck('id')->all()));
            $correction = InstructorEarning::line($earning->person_id, $event, InstructorEarningType::Correction, $figure->minus(new Money($total, $figure->currency)), null, $earning, $reason, $this->keyColumns->columns($by, 'instructor_earnings', 'made'));
            $correction->save();
            foreach ([...$waiting, $correction->id] as $key) {
                new InstructorEarningApproval(['instructor_earning_id' => $key, ...$this->approvedBy($by)])->save();
            }

            return $correction;
        });
    }

    /**
     * Write the line a paid-out reimbursement request's approval makes, inside the approval's transaction: one
     * `reimbursement` line owed to the request's person, naming the class where the request does, for the amount
     * approved, made by who approved it and approved as it is written, under the class's lock as an approval takes
     * it where there is a class (PAY-76).
     *
     * @param  ReimbursementRequest  $request  The request, its row locked by the caller.
     * @param  Money  $amount  What is approved, at least nothing, in the request's currency.
     * @param  ActedBy  $by  Who approves it: a person or a key.
     * @return InstructorEarning The line.
     */
    public function reimburse(ReimbursementRequest $request, Money $amount, ActedBy $by): InstructorEarning
    {
        return $this->connections->connection()->transaction(function () use ($request, $amount, $by): InstructorEarning {
            $event = $request->event_id === null ? null : Event::query()->whereKey($request->event_id)->lockForUpdate()->firstOrFail();
            $line = InstructorEarning::line($request->person_id, $event, InstructorEarningType::Reimbursement, $amount, null, null, null, $this->keyColumns->columns($by, 'instructor_earnings', 'made'));
            $line->save();
            new InstructorEarningApproval(['instructor_earning_id' => $line->id, ...$this->approvedBy($by)])->save();

            return $line;
        });
    }

    /**
     * Void a reimbursement line not paid, with a reason: a second `reimbursement` line for the negated
     * amount, naming the first and its class where it has one, made by who voids it and approved as it is
     * written, so the two net to nothing and nothing is changed (P7). Under the class's lock where there is one,
     * then the line's (PAY-77).
     *
     * @param  InstructorEarning  $line  The approval's line.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who voids it: a person or a key.
     * @return InstructorEarning|Refusal The negating line; a refusal with code `earningNotPayable` where the
     *                                   line is on a payment that stands, or `reimbursementRequestEnded`
     *                                   where it is voided already.
     */
    public function voidReimbursement(InstructorEarning $line, string $reason, ActedBy $by): InstructorEarning|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($line, $reason, $by): InstructorEarning|Refusal {
            $event = $line->event_id === null ? null : Event::query()->whereKey($line->event_id)->lockForUpdate()->firstOrFail();
            $locked = InstructorEarning::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            if ($locked->type !== InstructorEarningType::Reimbursement || $locked->corrects_earning_id !== null) {
                throw new \LogicException('Only the line a reimbursement request\'s approval wrote is voided.');
            }
            if (InstructorEarning::query()->where('corrects_earning_id', $locked->id)->where('type', InstructorEarningType::Reimbursement->value)->exists()) {
                return ReimbursementRequests::ended('void', 'voided');
            }
            if ($this->reader->paymentsOf([$locked->id]) !== []) {
                return new Refusal(RefusalCode::EarningNotPayable, 'This reimbursement is paid. Void the payment first.', 'The reimbursement line is on a payment that is not voided.');
            }
            $void = InstructorEarning::line($locked->person_id, $event, InstructorEarningType::Reimbursement, $locked->money()->negated(), null, $locked, $reason, $this->keyColumns->columns($by, 'instructor_earnings', 'made'));
            $void->save();
            new InstructorEarningApproval(['instructor_earning_id' => $void->id, ...$this->approvedBy($by)])->save();

            return $void;
        });
    }

    /**
     * Work a class out again, its row locked by the caller, and add each line that brings an instructor's
     * lines to their figure. For an instructor the treasurer has set a figure for, the line of nothing that
     * brings it before them again comes only where the figure the system works out now differs from the
     * one it works out from the facts of their last line worked out. A set works the class out first, so
     * that line's figure is the one the system stood at when the treasurer last set theirs.
     *
     * @param  Event  $event  The class, submitted, its row locked.
     * @return int How many lines were added.
     */
    private function workOut(Event $event): int
    {
        // A reimbursement line is not pay, so it is never worked out or corrected (PAY-76).
        $lines = InstructorEarning::query()->where('event_id', $event->id)->whereIn('type', InstructorEarningType::pay())->orderBy('id')->get()->all();
        $figures = $this->figures->of($event);
        if ($lines === []) {
            return $this->payLines($event, $figures);
        }
        $percents = array_map(static fn (array $figure): int => $figure['facts']->percent, $figures);
        $added = 0;
        foreach ($figures as $personKey => $figure) {
            $theirs = array_values(array_filter($lines, static fn (InstructorEarning $line): bool => $line->person_id === $personKey));
            $pay = array_values(array_filter($theirs, static fn (InstructorEarning $line): bool => $line->type === InstructorEarningType::Pay))[0] ?? null;
            if (! $pay instanceof InstructorEarning) {
                $added += $this->payLines($event, [$personKey => $figure]);

                continue;
            }
            $currency = $figure['amount']->currency;
            if (array_filter($theirs, static fn (InstructorEarning $line): bool => $line->madeByHand()) !== []) {
                $workedOut = array_values(array_filter($theirs, static fn (InstructorEarning $line): bool => $line->worked_out));
                $before = $workedOut === [] ? null : $workedOut[count($workedOut) - 1]->facts();
                if ($before !== null && EarningFigures::amountOf($before, $personKey, $percents, $currency)->amount === EarningFigures::amountOf($figure['facts'], $personKey, $percents, $currency)->amount) {
                    continue;
                }
                InstructorEarning::line($figure['person'], $event, InstructorEarningType::Correction, new Money(0, $currency), $figure['facts'], $pay, self::reasonAfterSet($before, $figure['facts'], $currency))->save();
                $added++;

                continue;
            }
            $workedOut = array_values(array_filter($theirs, static fn (InstructorEarning $line): bool => $line->worked_out));
            $before = $workedOut === [] ? null : $workedOut[count($workedOut) - 1]->facts();
            $total = array_sum(array_map(static fn (InstructorEarning $line): int => $line->amount, $theirs));
            $difference = max(0, $figure['amount']->amount) - $total;
            if ($difference === 0) {
                continue;
            }
            InstructorEarning::line($figure['person'], $event, InstructorEarningType::Correction, new Money($difference, $currency), $figure['facts'], $pay, self::reason($before, $figure['facts']))->save();
            $added++;
        }

        return $added;
    }

    /**
     * Who approves a line, as the columns of an approval keep it. An approval is never the system's.
     *
     * @param  ActedBy  $by  Who approves it.
     * @return array<string, ?int>
     *
     * @throws \LogicException When nobody approves it.
     */
    private function approvedBy(ActedBy $by): array
    {
        if ($by->isSystem()) {
            throw new \LogicException('A line is approved by a person or a key, never by the system.');
        }

        return $this->keyColumns->columns($by, 'instructor_earning_approvals', 'approved');
    }

    /**
     * Write a `pay` line for each figure, none below nothing.
     *
     * @param  Event  $event  The class.
     * @param  array<int, array{person: Person, amount: Money, facts: EarningFacts}>  $figures  The figures.
     * @return int How many lines were written.
     */
    private function payLines(Event $event, array $figures): int
    {
        foreach ($figures as $figure) {
            InstructorEarning::line($figure['person'], $event, InstructorEarningType::Pay, new Money(max(0, $figure['amount']->amount), $figure['amount']->currency), $figure['facts'])->save();
        }

        return count($figures);
    }

    /**
     * Which of the facts changed, by the words a reason names each by.
     *
     * @param  EarningFacts  $before  The facts of the last line worked out.
     * @param  EarningFacts  $now  The facts as they stand.
     * @return list<string>
     */
    private static function changes(EarningFacts $before, EarningFacts $now): array
    {
        return array_keys(array_filter([
            'the arrangement' => $before->terms->columns() !== $now->terms->columns(),
            'the meetings' => $before->meetings !== $now->meetings,
            'the hours scheduled' => $before->scheduledSeconds !== $now->scheduledSeconds,
            'the hours taught' => $before->taughtSeconds !== $now->taughtSeconds,
            'the head count' => $before->headCount !== $now->headCount,
            'the fees collected' => $before->feesCollected !== $now->feesCollected,
            'the percent' => $before->percent !== $now->percent,
        ]));
    }

    /**
     * The reason a line worked out again gives: which of the facts changed since the instructor's last line
     * worked out.
     *
     * @param  ?EarningFacts  $before  The facts of their last line worked out.
     * @param  EarningFacts  $now  The facts as they stand.
     */
    private static function reason(?EarningFacts $before, EarningFacts $now): string
    {
        $changed = $before === null ? [] : self::changes($before, $now);
        if ($changed === []) {
            return 'Worked out again.';
        }
        $last = array_pop($changed);
        $words = $changed === [] ? $last : implode(', ', $changed).' and '.$last;

        return "Worked out again after a change of {$words}.";
    }

    /**
     * The reason of the line of nothing that brings a figure the treasurer set before them again: what
     * changed since the instructor's last line worked out, a sentence for each fact the arrangement reads.
     *
     * @param  ?EarningFacts  $before  The facts of their last line worked out.
     * @param  EarningFacts  $now  The facts as they stand.
     * @param  string  $currency  The currency of the fees.
     */
    private static function reasonAfterSet(?EarningFacts $before, EarningFacts $now, string $currency): string
    {
        if ($before === null) {
            return 'What this was worked out from changed after this was set.';
        }
        $type = $now->terms->type;
        $sentences = [];
        $fees = $type === PayArrangementType::FeePercent ? $now->feesCollected - $before->feesCollected : 0;
        if ($fees < 0) {
            $sentences[] = 'A refund of '.LedgerAmounts::words(new Money($fees, $currency)->negated()).' came after this was set.';
        } elseif ($fees > 0) {
            $sentences[] = 'A payment of '.LedgerAmounts::words(new Money($fees, $currency)).' came after this was set.';
        }
        if ($type === PayArrangementType::PerAttendee && $now->headCount !== $before->headCount) {
            $sentences[] = "The head count went from {$before->headCount} to {$now->headCount} after this was set.";
        }
        $hourly = $type === PayArrangementType::Hourly;
        if ($hourly && $now->terms->hours === PaidHours::Taught && $now->taughtSeconds !== $before->taughtSeconds) {
            $sentences[] = 'The hours taught changed after this was set.';
        }
        $byMeeting = $type === PayArrangementType::Flat && $now->terms->per === FlatPayPer::Meeting && $now->meetings !== $before->meetings;
        if ($byMeeting || ($hourly && $now->terms->hours === PaidHours::Scheduled && $now->scheduledSeconds !== $before->scheduledSeconds)) {
            $sentences[] = 'The meetings changed after this was set.';
        }
        if ($before->terms->columns() !== $now->terms->columns() || $now->percent !== $before->percent) {
            $sentences[] = 'The arrangement changed after this was set.';
        }

        return $sentences === [] ? 'What this was worked out from changed after this was set.' : implode(' ', $sentences);
    }
}
