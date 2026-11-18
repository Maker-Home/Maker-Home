<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningType;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\People\Person;
use App\Support\InstructorPay\EarningFacts;
use App\Support\Memberships\Money;
use Illuminate\Database\ConnectionInterface;

/**
 * The one writer of what instructors earned and of the treasurer's approvals (docs/design.md INS-4,
 * INS-5, P7). Lines are only ever added.
 *
 * - When a class's attendance is submitted, each instructor it kept gets one `pay` line, worked out by
 *   {@see EarningFigures}, inside the submission's own transaction and under its lock of the class's row.
 * - Afterwards, when a fact the figures are worked from changes, the class is worked out again, under the
 *   same lock: where an instructor's figure differs from what the lines the system worked out for them
 *   total, a `correction` line for the difference is added, naming their `pay` line and saying in a short
 *   reason what changed. A second run adds nothing. A class that has no line yet, as one kept with none
 *   set and then set the one time, gets its `pay` lines then. The treasurer's own corrections are not
 *   counted against the figure, so working out again never undoes them.
 * - The treasurer approves a line, once: a second approval changes nothing. A correction the treasurer
 *   makes, with an amount and a reason, is approved as it is made. The treasurer approves and corrects
 *   their own lines as anyone's.
 *
 * Each act is audited as every record is. While the migration that adds the tables is pending, nothing is
 * worked out.
 */
final readonly class InstructorEarnings
{
    /**
     * @param  ConnectionInterface  $database  The transaction each act runs in.
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  EarningFigures  $figures  What each instructor of a class earned, as it stands.
     */
    public function __construct(
        private ConnectionInterface $database,
        private PayArrangementTables $tables,
        private EarningFigures $figures,
    ) {}

    /**
     * Work out the `pay` line of each instructor a class kept, as its attendance is submitted: inside the
     * submission's transaction, the class's row locked by it. A class that has lines already gets none.
     *
     * @param  Event  $event  The class, its row locked.
     */
    public function atSubmission(Event $event): void
    {
        if (! $this->tables->earningsAreThere() || InstructorEarning::query()->where('event_id', $event->id)->exists()) {
            return;
        }
        foreach ($this->figures->of($event) as $figure) {
            InstructorEarning::line($figure['person'], $event, InstructorEarningType::Pay, $figure['amount'], $figure['facts'])->save();
        }
    }

    /**
     * Work a submitted class out again from what stands, under its lock, and add each line that brings an
     * instructor's lines to their figure. A class not submitted, or not found, is left as it is.
     *
     * @param  string  $eventId  The class's public id.
     * @return int How many lines were added.
     */
    public function workOutAgain(string $eventId): int
    {
        if (! $this->tables->earningsAreThere()) {
            return 0;
        }

        return $this->database->transaction(function () use ($eventId): int {
            $event = Event::query()->where('public_id', $eventId)->lockForUpdate()->first();
            if (! $event instanceof Event || $event->attendance_submitted_at === null) {
                return 0;
            }
            $lines = InstructorEarning::query()->where('event_id', $event->id)->where('worked_out', true)->orderBy('id')->get()->all();
            $figures = $this->figures->of($event);
            if ($lines === []) {
                foreach ($figures as $figure) {
                    InstructorEarning::line($figure['person'], $event, InstructorEarningType::Pay, $figure['amount'], $figure['facts'])->save();
                }

                return count($figures);
            }
            $added = 0;
            foreach ($figures as $personKey => $figure) {
                $theirs = array_values(array_filter($lines, static fn (InstructorEarning $line): bool => $line->person_id === $personKey));
                $pay = array_values(array_filter($theirs, static fn (InstructorEarning $line): bool => $line->type === InstructorEarningType::Pay))[0] ?? null;
                if (! $pay instanceof InstructorEarning) {
                    InstructorEarning::line($figure['person'], $event, InstructorEarningType::Pay, $figure['amount'], $figure['facts'])->save();
                    $added++;

                    continue;
                }
                $total = array_sum(array_map(static fn (InstructorEarning $line): int => $line->amount, $theirs));
                $difference = $figure['amount']->amount - $total;
                if ($difference === 0) {
                    continue;
                }
                $last = $theirs[count($theirs) - 1]->facts();
                $reason = self::reason($last, $figure['facts']);
                InstructorEarning::line($figure['person'], $event, InstructorEarningType::Correction, new Money($difference, $figure['amount']->currency), $figure['facts'], $pay, $reason)->save();
                $added++;
            }

            return $added;
        });
    }

    /**
     * Approve a line, once: a line approved already is left as it is. The line's row is locked, so two
     * approvals at once approve it once.
     *
     * @param  InstructorEarning  $earning  The line.
     * @param  Person  $by  Who approves it.
     * @return InstructorEarning The line.
     */
    public function approve(InstructorEarning $earning, Person $by): InstructorEarning
    {
        return $this->database->transaction(static function () use ($earning, $by): InstructorEarning {
            $locked = InstructorEarning::query()->whereKey($earning->id)->lockForUpdate()->firstOrFail();
            if (! InstructorEarningApproval::query()->where('instructor_earning_id', $locked->id)->exists()) {
                new InstructorEarningApproval(['instructor_earning_id' => $locked->id, 'approved_by_person_id' => $by->id])->save();
            }

            return $locked;
        });
    }

    /**
     * Change what an instructor is owed for a class by an amount, with a reason: a correction line that
     * names the line given, made by the treasurer and approved as it is made.
     *
     * @param  InstructorEarning  $earning  The line corrected.
     * @param  Money  $amount  The difference, with its sign, in the line's currency.
     * @param  string  $reason  Why.
     * @param  Person  $by  Who makes it.
     * @return InstructorEarning The correction.
     */
    public function correct(InstructorEarning $earning, Money $amount, string $reason, Person $by): InstructorEarning
    {
        return $this->database->transaction(static function () use ($earning, $amount, $reason, $by): InstructorEarning {
            $event = Event::query()->whereKey($earning->event_id)->lockForUpdate()->firstOrFail();
            $correction = InstructorEarning::line($earning->person_id, $event, InstructorEarningType::Correction, $amount, null, $earning, $reason, $by);
            $correction->save();
            new InstructorEarningApproval(['instructor_earning_id' => $correction->id, 'approved_by_person_id' => $by->id])->save();

            return $correction;
        });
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
        if ($before === null) {
            return 'Worked out again.';
        }
        $changed = array_keys(array_filter([
            'the arrangement' => $before->terms->columns() !== $now->terms->columns(),
            'the meetings' => $before->meetings !== $now->meetings,
            'the hours scheduled' => $before->scheduledSeconds !== $now->scheduledSeconds,
            'the hours taught' => $before->taughtSeconds !== $now->taughtSeconds,
            'the head count' => $before->headCount !== $now->headCount,
            'the fees collected' => $before->feesCollected !== $now->feesCollected,
            'the percent' => $before->percent !== $now->percent,
        ]));
        if ($changed === []) {
            return 'Worked out again.';
        }
        $last = array_pop($changed);
        $words = $changed === [] ? $last : implode(', ', $changed).' and '.$last;

        return "Worked out again after a change of {$words}.";
    }
}
