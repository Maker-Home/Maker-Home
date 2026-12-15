<?php

declare(strict_types=1);

namespace App\Services\InstructorPay\Reports;

use App\Contracts\SettingsReader;
use App\Enums\Sessions\ProgramType;
use App\Models\InstructorPay\PersonEarning;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Support\Reports\ReportQuery;
use App\Support\System\SystemSettings;

/**
 * What the reports on instructor pay read alike of the classes they cover (docs/design.md INS-8, REP-2):
 * the classes whose attendance was submitted in a period, their names, programs and days, the lines on
 * file at a moment and the people they name, each in one statement however many classes. A class counts
 * from the moment its attendance was submitted, and a line from the moment it was made.
 */
final readonly class InstructorPayReportSessions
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
     * @return list<Session>
     */
    public function submittedIn(ReportQuery $query): array
    {
        return array_values(Session::query()->whereIn('program_id', Program::query()->select('id')->where('type', ProgramType::ClassProgram->value))
            ->where('attendance_submitted_at', '>=', $this->days->startOf($query->from)->format('Y-m-d H:i:s.uP'))
            ->where('attendance_submitted_at', '<=', $query->atText())
            ->orderBy('attendance_submitted_at')->orderBy('id')->get()->all());
    }

    /**
     * Some classes by their row keys, in one statement.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Session> By row key.
     */
    public function classes(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $sessions = [];
        foreach (Session::query()->whereKey(array_values(array_unique($keys)))->get()->all() as $session) {
            $sessions[$session->id] = $session;
        }

        return $sessions;
    }

    /**
     * The name of each of some classes, its own title or else its program's name, and its program's name,
     * as they are now, in one statement.
     *
     * @param  list<Session>  $sessions  The classes.
     * @return array<int, array{0: string, 1: ?string}> By the classes' row keys: the class's name and its program's.
     */
    public function names(array $sessions): array
    {
        $programKeys = array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, $sessions)));
        $programs = $programKeys === [] ? [] : Program::query()->whereKey($programKeys)->pluck('name', 'id')->all();
        $names = [];
        foreach ($sessions as $session) {
            $program = $programs[$session->program_id] ?? null;
            $program = is_string($program) ? $program : null;
            $names[$session->id] = [$session->title ?? $program ?? '', $program];
        }

        return $names;
    }

    /**
     * The day each of some classes starts on, where the organization is.
     *
     * @param  array<int, Session>  $sessions  The classes, by their row keys.
     * @return array<int, string> By the classes' row keys, `Y-m-d`.
     */
    public function startDays(array $sessions): array
    {
        return array_map(fn (Session $session): string => $this->days->dayOf($session->starts_at), $sessions);
    }

    /**
     * The lines of some classes on file at a moment, the oldest first, in one statement.
     *
     * @param  list<int>  $sessionKeys  The classes' row keys.
     * @param  ReportQuery  $query  The moment.
     * @return list<PersonEarning>
     */
    public function lines(array $sessionKeys, ReportQuery $query): array
    {
        if ($sessionKeys === []) {
            return [];
        }

        return array_values(PersonEarning::query()->whereIn('session_id', $sessionKeys)->where('created_at', '<=', $query->atText())->orderBy('id')->get()->all());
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
