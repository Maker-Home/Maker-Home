<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\EventGround\TimedClasses;
use App\Http\Resources\InstructorPay\TaughtEvent;
use App\Http\Resources\InstructorPay\TaughtMeeting;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use App\Services\Events\EventRules;
use App\Services\Memberships\MembershipDays;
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
 * with whether it was paid by the hours taught, its meetings, and for such a class this instructor's own
 * times and no other's, since with the class's rate another's times are their pay; and with what this
 * instructor's lines for it come to, all of them, those approved and those paid. A page is read in a fixed
 * number of statements however many classes it holds. While the migration that adds what a class keeps at
 * its submission is pending, none is listed.
 */
final readonly class TaughtEventReader
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  TimeEntriesTable  $timeEntries  Whether the times are there yet.
     * @param  CursorPager  $pager  Pages the list and seals its cursors.
     * @param  MembershipDays  $days  Where a year starts, where the organization is.
     * @param  EventRules  $rules  What each class is called.
     * @param  TimedClasses  $timed  Which classes were paid by the hours taught.
     * @param  InstructorEarningReader  $earnings  The approvals and the payments of the lines.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private TimeEntriesTable $timeEntries,
        private CursorPager $pager,
        private MembershipDays $days,
        private EventRules $rules,
        private TimedClasses $timed,
        private InstructorEarningReader $earnings,
    ) {}

    /**
     * One page of the classes a person taught that were submitted in a year, the latest first.
     *
     * @param  Person  $person  The instructor.
     * @param  int  $year  The calendar year.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Event>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, int $year, PageRequest $page): Page|Refusal
    {
        if (! $this->tables->keptAreThere()) {
            return Page::empty($page);
        }
        $query = Event::query()
            ->whereIn('id', SubmittedPayShare::query()->where('person_id', $person->id)->select('event_id'))
            ->whereNotNull('attendance_submitted_at')
            ->where('attendance_submitted_at', '>=', $this->days->startOf(sprintf('%04d-01-01', $year)))
            ->where('attendance_submitted_at', '<', $this->days->startOf(sprintf('%04d-01-01', $year + 1)))
            ->orderByDesc('attendance_submitted_at')->orderByDesc('id');

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<Event>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The answers for some classes a person taught, in the order given.
     *
     * @param  Person  $person  The instructor.
     * @param  list<Event>  $events  The classes.
     * @return list<TaughtEvent>
     */
    public function answers(Person $person, array $events): array
    {
        if ($events === []) {
            return [];
        }
        $eventKeys = array_map(static fn (Event $event): int => $event->id, $events);
        $titles = $this->rules->of($events);
        $timed = array_flip($this->timed->timedOf($events));
        $meetings = [];
        foreach (EventMeeting::query()->whereIn('event_id', $eventKeys)->orderBy('starts_at')->orderBy('id')->get()->all() as $meeting) {
            $meetings[$meeting->event_id][] = $meeting;
        }
        $entries = $this->ownEntries($person, $meetings, $timed);
        $lines = [];
        if ($this->tables->earningsAreThere()) {
            $lines = array_values(InstructorEarning::query()->where('person_id', $person->id)->whereIn('event_id', $eventKeys)->orderBy('id')->get()->all());
        }
        $lineKeys = array_map(static fn (InstructorEarning $line): int => $line->id, $lines);
        $approved = array_flip($this->earnings->approvedOf($lineKeys));
        $paid = $this->earnings->paymentsOf($lineKeys);
        $byEvent = [];
        foreach ($lines as $line) {
            if ($line->event_id !== null) {
                $byEvent[$line->event_id][] = $line;
            }
        }

        return array_map(static function (Event $event) use ($titles, $timed, $meetings, $entries, $byEvent, $approved, $paid): TaughtEvent {
            $isTimed = isset($timed[$event->id]);
            $ofEvent = $byEvent[$event->id] ?? [];

            return new TaughtEvent(
                Reference::byId($event->publicId(), isset($titles[$event->id]) ? $titles[$event->id]->title : ''),
                $isTimed,
                array_map(static function (EventMeeting $meeting) use ($isTimed, $entries): TaughtMeeting {
                    $entry = $isTimed ? ($entries[$meeting->id] ?? null) : null;

                    return new TaughtMeeting($meeting->publicId(), $meeting->starts_at, $meeting->ends_at, $entry?->started_at, $entry?->stopped_at);
                }, $meetings[$event->id] ?? []),
                self::totals($ofEvent),
                self::totals(array_values(array_filter($ofEvent, static fn (InstructorEarning $line): bool => isset($approved[$line->id])))),
                self::totals(array_values(array_filter($ofEvent, static fn (InstructorEarning $line): bool => isset($paid[$line->id])))),
            );
        }, $events);
    }

    /**
     * This person's own times of the meetings of the timed classes, in one statement: never another
     * instructor's.
     *
     * @param  Person  $person  The instructor.
     * @param  array<int, list<EventMeeting>>  $meetings  The meetings, by their class's row key.
     * @param  array<int, int>  $timed  The timed classes, by row key.
     * @return array<int, EventTimeEntry> By the meeting's row key.
     */
    private function ownEntries(Person $person, array $meetings, array $timed): array
    {
        $meetingKeys = [];
        foreach ($meetings as $eventKey => $ofEvent) {
            if (isset($timed[$eventKey])) {
                foreach ($ofEvent as $meeting) {
                    $meetingKeys[] = $meeting->id;
                }
            }
        }
        if ($meetingKeys === [] || ! $this->timeEntries->isThere()) {
            return [];
        }
        $entries = [];
        foreach (EventTimeEntry::query()->whereIn('meeting_id', $meetingKeys)->where('person_id', $person->id)->get()->all() as $entry) {
            $entries[$entry->meeting_id] = $entry;
        }

        return $entries;
    }

    /**
     * What some lines come to, added up for each currency, by the currency's code.
     *
     * @param  list<InstructorEarning>  $lines  The lines.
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
