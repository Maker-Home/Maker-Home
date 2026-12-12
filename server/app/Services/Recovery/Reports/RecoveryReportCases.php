<?php

declare(strict_types=1);

namespace App\Services\Recovery\Reports;

use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryFixStep;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Recovery\RecoveryCaseMessages;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryReader;
use App\Support\Recovery\RecoveryCaseDetails;
use App\Support\Recovery\RecoveryReportCase;
use App\Support\Recovery\RecoveryRetryKeys;
use Carbon\CarbonImmutable;

/**
 * The cases of failed payments as the reports of failed payments read them at a moment (docs/design.md
 * PAY-31, REP-1, REP-2, REP-8): which were opened, where each stood then by the one decider
 * ({@see RecoveryReader::getDetailsAt()}), and what each failed, was paid and lost. Every case a report needs is
 * read in a fixed number of statements, however many there are: none is read alone. Nothing is stored.
 *
 * What a case failed is what its lines owed at the moment it opened. A case is recovered when its last
 * line came to owe nothing ({@see LedgerReader::settledAt()}). What a case lost is what its lines owed at
 * the moment it ended: an admin's closing, where it was closed; a void of what was left of its lines, just
 * before each line's last void; an end of what it is for that nothing was written for yet, the moment it
 * is read at. The step that led to a payment is the last thing done before it ({@see RecoveryFixStep}).
 */
final readonly class RecoveryReportCases
{
    /**
     * @param  RecoveryReader  $reader  Where each case stood.
     * @param  LedgerReader  $ledger  What each line owed at a moment, and when it came to owe nothing.
     * @param  MembershipDays  $days  The organization's days.
     * @param  RecoveryCaseMessages  $messages  When each message about a case was made.
     * @param  RecoveryCaseNotes  $notes  When each contact was logged on a case.
     */
    public function __construct(
        private RecoveryReader $reader,
        private LedgerReader $ledger,
        private MembershipDays $days,
        private RecoveryCaseMessages $messages,
        private RecoveryCaseNotes $notes,
    ) {}

    /**
     * The cases opened by a moment and not closed by an admin by then, the oldest first: those that may
     * be open then.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<RecoveryCase>
     */
    public function notClosedBy(\DateTimeImmutable $at): array
    {
        $madeBy = $at->format('Y-m-d H:i:s.uP');

        return array_values(RecoveryCase::query()->where('opened_at', '<=', $madeBy)
            ->whereNotIn('id', RecoveryClosure::query()->where('closed_at', '<=', $madeBy)->select('recovery_case_id'))
            ->orderBy('opened_at')->orderBy('id')->get()->all());
    }

    /**
     * The cases opened on the days of a period, by the moment, the oldest first.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     * @param  \DateTimeImmutable  $at  The moment the period is read at.
     * @return list<RecoveryCase>
     */
    public function openedIn(string $from, string $to, \DateTimeImmutable $at): array
    {
        return array_values(RecoveryCase::query()->whereBetween('opened_on', [$from, $to])->where('opened_at', '<=', $at->format('Y-m-d H:i:s.uP'))
            ->orderBy('opened_at')->orderBy('id')->get()->all());
    }

    /**
     * The cases recovered in a period: opened by its end, and whose last line came to owe nothing on one
     * of its days, by the moment it is read at.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  \DateTimeImmutable  $at  The moment the period is read at, its end.
     * @return list<RecoveryReportCase>
     */
    public function recoveredIn(string $from, \DateTimeImmutable $at): array
    {
        $start = $this->days->startOf($from);
        $madeBy = $at->format('Y-m-d H:i:s.uP');
        $cases = array_values(RecoveryCase::query()->where('opened_at', '<=', $madeBy)
            ->whereNotIn('id', RecoveryClosure::query()->where('closed_at', '<', $start->format('Y-m-d H:i:s.uP'))->select('recovery_case_id'))
            ->orderBy('opened_at')->orderBy('id')->get()->all());

        return array_values(array_filter($this->read($cases, $at), static fn (RecoveryReportCase $one): bool => $one->recoveredAt !== null && $one->recoveredAt >= $start));
    }

    /**
     * Each of some cases as it stood at a moment, in the order given.
     *
     * @param  list<RecoveryCase>  $cases  The cases, each opened by the moment.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<RecoveryReportCase>
     */
    public function read(array $cases, \DateTimeImmutable $at): array
    {
        if ($cases === []) {
            return [];
        }
        $details = $this->reader->getDetailsAt($cases, $at);
        $standings = array_map($this->reader->standingFrom(...), $details);
        $lineKeys = [];
        foreach ($details as $one) {
            foreach ($one->lines as $line) {
                $lineKeys[] = $line->id;
            }
        }
        $lineKeys = array_values(array_unique($lineKeys));
        $settled = $this->ledger->settledAt($lineKeys);
        $lastVoids = $this->lastVoids($lineKeys, $at);

        // What each line owed when its case opened, and when an ended case ended, asked in one statement.
        $asked = [];
        $where = [];
        foreach ($cases as $case) {
            $endedAt = $standings[$case->id] === RecoveryCaseStanding::Ended ? $details[$case->id]->closure?->closed_at : null;
            foreach ($details[$case->id]->lines as $line) {
                $where[$case->id]['failed'][] = count($asked);
                $asked[] = [$line->id, $case->opened_at];
                if ($standings[$case->id] !== RecoveryCaseStanding::Ended) {
                    continue;
                }
                $where[$case->id]['lost'][] = count($asked);
                $asked[] = [$line->id, match (true) {
                    $endedAt !== null => $endedAt,
                    $details[$case->id]->allVoid && isset($lastVoids[$line->id]) => $lastVoids[$line->id]->modify('-1 microsecond'),
                    default => $at,
                }];
            }
        }
        $owed = $this->ledger->owedAtEach($asked);
        $recovered = [];
        foreach ($cases as $case) {
            $recovered[$case->id] = $standings[$case->id] === RecoveryCaseStanding::Recovered ? $this->recoveredAt($details[$case->id]->lines, $settled, $at) : null;
        }
        $steps = $this->steps($cases, $details, $recovered);

        $read = [];
        foreach ($cases as $case) {
            $sum = static fn (string $which): int => array_sum(array_map(static fn (int $position): int => $owed[$position] ?? 0, $where[$case->id][$which] ?? []));
            $read[] = new RecoveryReportCase($case, $details[$case->id], $standings[$case->id], $sum('failed'), $recovered[$case->id], $sum('lost'), $steps[$case->id] ?? null);
        }

        return $read;
    }

    /**
     * When a case's last line came to owe nothing, where every line of it did by the moment; null where
     * one owes, or came to owe nothing after.
     *
     * @param  list<InvoiceLine>  $lines  The case's lines.
     * @param  array<int, ?CarbonImmutable>  $settled  When each line came to owe nothing, by row key.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function recoveredAt(array $lines, array $settled, \DateTimeImmutable $at): ?CarbonImmutable
    {
        $last = null;
        foreach ($lines as $line) {
            $one = $settled[$line->id] ?? null;
            if ($one === null || $one > $at) {
                return null;
            }
            $last = $last === null || $one > $last ? $one : $last;
        }

        return $last;
    }

    /**
     * When each line was last voided by a moment, read in one statement.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, \DateTimeImmutable> By row key; a line not voided is left out.
     */
    private function lastVoids(array $lineKeys, \DateTimeImmutable $at): array
    {
        if ($lineKeys === []) {
            return [];
        }
        $last = [];
        foreach (InvoiceAdjustment::query()->whereIn('invoice_line_id', $lineKeys)->where('type', LedgerAdjustmentType::Void->value)->where('created_at', '<=', $at->format('Y-m-d H:i:s.uP'))
            ->groupBy('invoice_line_id')->selectRaw('invoice_line_id, max(created_at) as at')->toBase()->get() as $row) {
            $last[(int) $row->invoice_line_id] = CarbonImmutable::parse((string) $row->at)->utc()->toDateTimeImmutable();
        }

        return $last;
    }

    /**
     * The step that led to the payment of each recovered case (PAY-31): a retry where the charge that paid,
     * the last of its charges ordered by then that succeeded, was one the schedule made; else a contact, where one was logged after the last message and before
     * the payment; else a message, where one went before the payment; else none. The messages and the
     * contacts of every case are read in one statement each.
     *
     * @param  list<RecoveryCase>  $cases  The cases.
     * @param  array<int, RecoveryCaseDetails>  $details  What was read of each, by row key.
     * @param  array<int, ?CarbonImmutable>  $recovered  When each was paid, by row key; null for one not recovered.
     * @return array<int, RecoveryFixStep> By row key, for each recovered case.
     */
    private function steps(array $cases, array $details, array $recovered): array
    {
        $paid = array_values(array_filter($cases, static fn (RecoveryCase $case): bool => $recovered[$case->id] !== null));
        if ($paid === []) {
            return [];
        }
        $messages = $this->messages->momentsOf(array_map(static fn (RecoveryCase $case): string => $case->public_id, $paid));
        $contacts = $this->notes->contactsOf(array_map(static fn (RecoveryCase $case): int => $case->id, $paid));
        $steps = [];
        foreach ($paid as $case) {
            $at = $recovered[$case->id];
            if ($at === null) {
                continue;
            }
            $payer = null;
            foreach ($details[$case->id]->charges as $charge) {
                if ($charge->state === PaymentsChargeState::Succeeded && $charge->ordered_at <= $at) {
                    $payer = $charge;
                }
            }
            $lastMessage = null;
            foreach ($messages[$case->public_id] ?? [] as $moment) {
                if ($moment < $at) {
                    $lastMessage = $moment;
                }
            }
            $contacted = false;
            foreach ($contacts[$case->id] ?? [] as $moment) {
                $contacted = $contacted || ($moment < $at && ($lastMessage === null || $moment > $lastMessage));
            }
            $steps[$case->id] = match (true) {
                $payer instanceof Charge && RecoveryRetryKeys::isScheduled($payer->origin_key) => RecoveryFixStep::Retry,
                $contacted => RecoveryFixStep::Contact,
                $lastMessage !== null => RecoveryFixStep::Message,
                default => RecoveryFixStep::None,
            };
        }

        return $steps;
    }
}
