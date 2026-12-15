<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;
use App\Http\Requests\Calendar\ListSessionsRequest;
use App\Http\Resources\Calendar\Session;
use App\Http\Resources\Calendar\SessionInstructor;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionResources;
use App\Support\Api\PageRequest;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Sessions\CalendarFilter;
use App\Support\Sessions\CalendarViewer;

/**
 * The admins' list of sessions, declared as a report (docs/design.md REP-3, ADM-1, EVT-26), so it can be
 * saved as a view, exported and sent on a schedule: every session on file by the end of a day, drafts,
 * private and canceled ones included, by its start, under the search and
 * the filters of the list `listSessions` by the same names, read as the admins' list of sessions reads it:
 * every state where none is asked, and as a caller who reads every session. It reads its rows through the
 * list itself ({@see SessionLists::calendar()}), a page at a time, each value checked by the list's own
 * rules, and each row as the list answers it ({@see SessionResources::calendar()}), so its state, its place and
 * who teaches it are as the list works them out now. It needs the permission that reads every session, and holds no
 * personal data: a row is about a session and names no person but those who teach it, whom the session's
 * own pages name to everyone.
 *
 * A row about nobody tells of every session, drafts and private ones among them, so the report is run only
 * by a caller who holds the permission for every record ({@see WholeReport}), as the list is answered.
 */
final readonly class ManagedSessionListReport implements ListReport, WholeReport
{
    /** How many sessions are read at once, the largest page the list gives. */
    private const int BATCH = PageRequest::MAXIMUM_LIMIT;

    /**
     * @param  SessionLists  $lists  The list itself.
     * @param  SessionResources  $resources  Each row, as the list answers it.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     */
    public function __construct(
        private SessionLists $lists,
        private SessionResources $resources,
        private ListFilters $filters,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'managedSessionList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Events';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every event on file by the end of a day, drafts and private ones included, by when each first meets. Each event\'s state, place and teachers are shown as they are now, even for a past day.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Starts', 'When it starts.'),
        ];
    }

    /**
     * The search and the filters of the list of sessions, by their names there, but its filter of the caller's
     * own registrations, which a report run for the organization has none of.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('from', 'Only events that start on this day or later, where the organization is, written Y-m-d.'),
            new ReportParameter('until', 'Only events that start on this day or earlier, where the organization is, written Y-m-d.'),
            ReportParameter::datePreset(ListSessionsRequest::class),
            new ReportParameter('state', 'Only events in this state.', array_map(static fn (SessionState $state): string => $state->value, SessionState::cases())),
            new ReportParameter('audience', 'Only events for this audience.', array_map(static fn (ProgramAudience $audience): string => $audience->value, ProgramAudience::cases())),
            new ReportParameter('categoryId', 'Only events that name this category, by its id.'),
            new ReportParameter('type', 'Only sessions of a class, or only sessions of an event.', array_map(static fn (ProgramType $type): string => $type->value, ProgramType::cases())),
            new ReportParameter('programId', 'Only classes of this program, by its id.'),
            new ReportParameter('areaId', 'Only events held in this area, by its id.'),
            new ReportParameter('instructorId', 'Only events this person teaches, by their id.'),
            new ReportParameter('firstOfRunId', 'Only the events of the run whose first event this is, that event included, by its id.', asks: Permission::EventsSessionView),
            new ReportParameter('free', 'Only the events that cost nothing, with true; only those that cost something, with false.', ['true', 'false']),
            new ReportParameter('registration', 'Only events a person comes to this way.', array_map(static fn (SessionRegistration $registration): string => $registration->value, SessionRegistration::cases())),
            new ReportParameter('coming', 'Only the events still to end, with true.', ['true', 'false']),
            new ReportParameter('needsTeacher', 'Only the classes that need a teacher, with true; only the events that do not, with false.', ['true', 'false']),
            new ReportParameter('search', 'Only the events whose name holds every word, case ignored.'),
        ];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('title', 'Event', ReportColumnType::Text),
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('program', 'Program', ReportColumnType::Text),
            new ReportColumn('startsAt', 'Starts', ReportColumnType::Text),
            new ReportColumn('placeType', 'Location type', ReportColumnType::Text),
            new ReportColumn('place', 'Location', ReportColumnType::Text),
            new ReportColumn('state', 'Status', ReportColumnType::Text),
            new ReportColumn('private', 'Private', ReportColumnType::Boolean),
            new ReportColumn('audience', 'Who it is for', ReportColumnType::Text),
            new ReportColumn('registration', 'Registration', ReportColumnType::Text),
            new ReportColumn('instructors', 'Instructors', ReportColumnType::Text),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that reads every session as admins see it.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsSessionView];
    }

    /**
     * It holds no personal data: the only people it names teach the session, as its pages say to everyone.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * Its list's operation asks nothing for everyone beside the report's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function listPermissions(): array
    {
        return [];
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * A past day tells when each session was made, which the list shows already.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * The sessions on file at the query's moment that the list's filters keep, in the list's order, read a
     * page of the list at a time, each page answered as the list answers it. A filter the list would
     * refuse finds none, and one that names a category, a program or an area not on file finds none, as
     * the list does.
     *
     * @param  ReportQuery  $query  The day, and the list's filters, a preset already turned into its days.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListSessionsRequest, $query->parameters)) {
            return [];
        }
        $filter = self::filterOf($query);
        $rows = [];
        $cursor = null;
        do {
            $page = $this->lists->calendar($filter, true, new PageRequest($cursor, self::BATCH), everySession: true);
            if ($page instanceof Refusal) {
                return $rows;
            }
            foreach ($this->resources->calendar($page->items, new CalendarViewer(null), everySession: true) as $session) {
                if ($session->createdAt > $query->at) {
                    continue;
                }
                $rows[] = new ReportRowValues(null, self::cells($session));
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $rows;
    }

    /**
     * The list's search and filters for the query, already accepted, with every state where none is asked,
     * as the admins' list of sessions asks it.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     */
    private static function filterOf(ReportQuery $query): CalendarFilter
    {
        $state = $query->parameter('state');
        $audience = $query->parameter('audience');
        $needsTeacher = $query->parameter('needsTeacher');
        $search = $query->parameter('search');
        $words = $search === null ? [] : preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);

        $type = $query->parameter('type');
        $free = $query->parameter('free');
        $registration = $query->parameter('registration');

        return new CalendarFilter(
            from: $query->parameter('from'),
            until: $query->parameter('until'),
            categoryId: $query->parameter('categoryId'),
            type: $type === null ? null : ProgramType::from($type),
            programId: $query->parameter('programId'),
            free: $free === null ? null : $free === 'true',
            registration: $registration === null ? null : SessionRegistration::from($registration),
            comingOnly: $query->parameter('coming') === 'true',
            instructorId: $query->parameter('instructorId'),
            needsTeacher: $needsTeacher === null ? null : $needsTeacher === 'true',
            states: $state === null ? SessionState::cases() : [SessionState::from($state)],
            audience: $audience === null ? null : ProgramAudience::from($audience),
            areaId: $query->parameter('areaId'),
            firstOfRunId: $query->parameter('firstOfRunId'),
            words: $words === false ? [] : $words,
        );
    }

    /**
     * One session's cells, as the list answers it.
     *
     * @param  Session  $session  The session, as the list answers it to a caller who reads every session.
     * @return array<string, string|bool|null>
     */
    private static function cells(Session $session): array
    {
        $place = $session->place;

        return [
            'title' => $session->title,
            'type' => $session->type->value,
            'program' => $session->program->name,
            'startsAt' => self::moment($session->startsAt),
            'placeType' => $place?->type->value,
            'place' => match ($place?->type) {
                SessionPlaceType::Area => $place->area?->name,
                SessionPlaceType::Elsewhere => $place->words,
                default => null,
            },
            'state' => $session->state?->value,
            'private' => $session->private,
            'audience' => $session->whoCanCome->audience->value,
            'registration' => $session->registration?->value,
            'instructors' => $session->instructors === null || $session->instructors === [] ? null : implode(', ', array_map(static fn (SessionInstructor $instructor): string => $instructor->name, $session->instructors)),
        ];
    }

    /**
     * A moment as a cell writes it, in UTC.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function moment(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
