<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Sessions\TimedSessions;
use App\Http\Resources\InstructorPay\TaughtSession;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Models\InstructorPay\PersonEarning;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Models\TimeEntries\TimeEntry;
use App\Services\Memberships\MembershipDays;
use App\Services\Sessions\SessionRules;
use App\Services\TimeEntries\TimeEntriesTable;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Memberships\Money as Amount;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The classes one instructor taught (docs/design.md INS-1, INS-2, INS-7): each class whose attendance is
 * submitted and which kept them among its instructors then, paid or not, the latest submitted first, a page
 * of one calendar year at a time by the moment it was submitted, where the organization is. Each is given
 * with whether it was paid by the hours taught, its scheduled start and end, and for such a class this
 * instructor's own times and no other's, since with the class's rate another's times are their pay; and with what this
 * instructor's lines for it come to, all of them, those approved and those paid. A page is read in a fixed
 * number of statements however many classes it holds. While the migration that adds what a class keeps at
 * its submission is pending, none is listed.
 */
final readonly class TaughtSessionReader
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  TimeEntriesTable  $timeEntries  Whether the times are there yet.
     * @param  CursorPager  $pager  Pages the list and seals its cursors.
     * @param  MembershipDays  $days  Where a year starts, where the organization is.
     * @param  SessionRules  $rules  What each class is called.
     * @param  TimedSessions  $timed  Which classes were paid by the hours taught.
     * @param  PersonEarningReader  $earnings  The approvals and the payments of the lines.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private TimeEntriesTable $timeEntries,
        private CursorPager $pager,
        private MembershipDays $days,
        private SessionRules $rules,
        private TimedSessions $timed,
        private PersonEarningReader $earnings,
    ) {}

    /**
     * One page of the classes a person taught that were submitted in a year, the latest first.
     *
     * @param  Person  $person  The instructor.
     * @param  int  $year  The calendar year.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Session>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, int $year, PageRequest $page): Page|Refusal
    {
        if (! $this->tables->keptAreThere()) {
            return Page::empty($page);
        }
        $query = Session::query()
            ->whereIn('id', SubmittedPayShare::query()->where('person_id', $person->id)->select('session_id'))
            ->whereNotNull('attendance_submitted_at')
            ->where('attendance_submitted_at', '>=', $this->days->startOf(sprintf('%04d-01-01', $year)))
            ->where('attendance_submitted_at', '<', $this->days->startOf(sprintf('%04d-01-01', $year + 1)))
            ->orderByDesc('attendance_submitted_at')->orderByDesc('id');

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<Session>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The answers for some classes a person taught, in the order given.
     *
     * @param  Person  $person  The instructor.
     * @param  list<Session>  $sessions  The classes.
     * @return list<TaughtSession>
     */
    public function getResources(Person $person, array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $sessionKeys = array_map(static fn (Session $session): int => $session->id, $sessions);
        $titles = $this->rules->of($sessions);
        $timed = array_flip($this->timed->listTimed($sessions));
        $entries = $this->ownEntries($person, array_values(array_filter($sessionKeys, static fn (int $key): bool => isset($timed[$key]))));
        $lines = [];
        if ($this->tables->earningsAreThere()) {
            $lines = array_values(PersonEarning::query()->where('person_id', $person->id)->whereIn('session_id', $sessionKeys)->orderBy('id')->get()->all());
        }
        $lineKeys = array_map(static fn (PersonEarning $line): int => $line->id, $lines);
        $approved = array_flip($this->earnings->approvedOf($lineKeys));
        $paid = $this->earnings->paymentsOf($lineKeys);
        $bySession = [];
        foreach ($lines as $line) {
            if ($line->session_id !== null) {
                $bySession[$line->session_id][] = $line;
            }
        }

        return array_map(static function (Session $session) use ($titles, $timed, $entries, $bySession, $approved, $paid): TaughtSession {
            $isTimed = isset($timed[$session->id]);
            $entry = $isTimed ? ($entries[$session->id] ?? null) : null;
            $ofSession = $bySession[$session->id] ?? [];

            return new TaughtSession(
                Reference::byId($session->publicId(), isset($titles[$session->id]) ? $titles[$session->id]->title : ''),
                $isTimed,
                $session->starts_at,
                $session->ends_at,
                $entry?->started_at,
                $entry?->stopped_at,
                self::totals($ofSession),
                self::totals(array_values(array_filter($ofSession, static fn (PersonEarning $line): bool => isset($approved[$line->id])))),
                self::totals(array_values(array_filter($ofSession, static fn (PersonEarning $line): bool => isset($paid[$line->id])))),
            );
        }, $sessions);
    }

    /**
     * This person's own times at the timed sessiones, in one statement: never another instructor's.
     *
     * @param  Person  $person  The instructor.
     * @param  list<int>  $sessionKeys  The timed sessiones' row keys.
     * @return array<int, TimeEntry> By the session's row key.
     */
    private function ownEntries(Person $person, array $sessionKeys): array
    {
        if ($sessionKeys === [] || ! $this->timeEntries->isThere()) {
            return [];
        }
        $entries = [];
        foreach (TimeEntry::query()->whereIn('session_id', $sessionKeys)->where('person_id', $person->id)->get()->all() as $entry) {
            $entries[$entry->session_id] = $entry;
        }

        return $entries;
    }

    /**
     * What some lines come to, added up for each currency, by the currency's code.
     *
     * @param  list<PersonEarning>  $lines  The lines.
     * @return list<Money>
     */
    private static function totals(array $lines): array
    {
        $totals = [];
        foreach ($lines as $line) {
            $totals[$line->currency] = ($totals[$line->currency] ?? 0) + $line->amount;
        }
        ksort($totals, SORT_STRING);
        $answers = [];
        foreach ($totals as $currency => $amount) {
            $answers[] = Money::of(new Amount($amount, (string) $currency));
        }

        return $answers;
    }
}
