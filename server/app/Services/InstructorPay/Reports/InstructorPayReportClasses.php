<?php

declare(strict_types=1);

namespace App\Services\InstructorPay\Reports;

use App\Contracts\SettingsReader;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Reports\ReportQuery;
use App\Support\System\SystemSettings;

/**
 * What the reports on instructor pay read alike of the classes they cover (docs/design.md INS-8, REP-2):
 * the classes whose attendance was submitted in a period, their names, courses and meetings, the lines on
 * file at a moment and the people they name, each in one statement however many classes. A class counts
 * from the moment its attendance was submitted, and a line from the moment it was made.
 */
final readonly class InstructorPayReportClasses
{
    /**
     * @param  MembershipDays  $days  The organization's days.
     * @param  SettingsReader  $settings  The organization's currency.
     */
    public function __construct(
        private MembershipDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * The classes whose attendance was submitted on the days of a query and by its moment, in the order
     * they were submitted.
     *
     * @param  ReportQuery  $query  The days and the moment.
     * @return list<Event>
     */
    public function submittedIn(ReportQuery $query): array
    {
        return array_values(Event::query()->whereNotNull('course_id')
            ->where('attendance_submitted_at', '>=', $this->days->startOf($query->from)->format('Y-m-d H:i:s.uP'))
            ->where('attendance_submitted_at', '<=', $query->atText())
            ->orderBy('attendance_submitted_at')->orderBy('id')->get()->all());
    }

    /**
     * Some classes by their row keys, in one statement.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Event> By row key.
     */
    public function classes(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $classes = [];
        foreach (Event::query()->whereKey(array_values(array_unique($keys)))->get()->all() as $event) {
            $classes[$event->id] = $event;
        }

        return $classes;
    }

    /**
     * The name of each of some classes, its own title or else its course's name, and its course's name,
     * as they are now, in one statement.
     *
     * @param  list<Event>  $events  The classes.
     * @return array<int, array{0: string, 1: ?string}> By the classes' row keys: the class's name and its course's.
     */
    public function names(array $events): array
    {
        $courseKeys = array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $events))));
        $courses = $courseKeys === [] ? [] : Course::query()->whereKey($courseKeys)->pluck('name', 'id')->all();
        $names = [];
        foreach ($events as $event) {
            $course = $event->course_id === null ? null : $courses[$event->course_id] ?? null;
            $course = is_string($course) ? $course : null;
            $names[$event->id] = [$event->title ?? $course ?? '', $course];
        }

        return $names;
    }

    /**
     * The meetings of each of some classes, in the order they were made, in one statement.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @return array<int, list<EventMeeting>> By the classes' row keys; a class with none is left out.
     */
    public function meetings(array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }
        $meetings = [];
        foreach (EventMeeting::query()->whereIn('event_id', $eventKeys)->orderBy('id')->get()->all() as $meeting) {
            $meetings[$meeting->event_id][] = $meeting;
        }

        return $meetings;
    }

    /**
     * The day each of some classes' last meeting starts on, from meetings already read.
     *
     * @param  array<int, list<EventMeeting>>  $meetings  The meetings of each class.
     * @return array<int, string> By the classes' row keys, `Y-m-d`.
     */
    public function lastDays(array $meetings): array
    {
        $days = [];
        foreach ($meetings as $eventKey => $ofClass) {
            $last = null;
            foreach ($ofClass as $meeting) {
                $last = $last === null || $meeting->starts_at > $last ? $meeting->starts_at : $last;
            }
            if ($last !== null) {
                $days[$eventKey] = $this->days->dayOf($last);
            }
        }

        return $days;
    }

    /**
     * The lines of some classes on file at a moment, the oldest first, in one statement.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @param  ReportQuery  $query  The moment.
     * @return list<InstructorEarning>
     */
    public function lines(array $eventKeys, ReportQuery $query): array
    {
        if ($eventKeys === []) {
            return [];
        }

        return array_values(InstructorEarning::query()->whereIn('event_id', $eventKeys)->where('created_at', '<=', $query->atText())->orderBy('id')->get()->all());
    }

    /**
     * Some people by their row keys, in one statement.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Person> By row key; a person not on file is left out.
     */
    public function people(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $people = [];
        foreach (Person::query()->whereKey(array_values(array_unique($keys)))->get()->all() as $person) {
            $people[$person->id] = $person;
        }

        return $people;
    }

    /**
     * The day a moment falls on, in the organization's time zone.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    public function dayOf(\DateTimeInterface $moment): string
    {
        return $this->days->dayOf($moment);
    }

    /**
     * The organization's currency, which a class's fees are in.
     */
    public function currency(): string
    {
        return $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
    }
}
