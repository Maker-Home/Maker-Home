<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SessionInstructor;
use App\ApiClient\SessionList;
use App\ApiClient\SessionState;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Psr\Clock\ClockInterface;

/**
 * The card Past sessions of a program's tab Sessions (docs/design.md EVT-1, REP-3; decision 3 of the shape):
 * the sessions of the program that are over, newest first, each with its day, its instructors, and how many
 * registered, checked in and completed, the counts the session's own answer gives (registeredCount,
 * checkedInCount, completedCount), and under them one row of the totals across them, a total drawn as a dash
 * where a count was not given. It reads the program's published and private sessions that started up to
 * today (listSessions), the first page with the page's other reads and with their count. Where they number
 * {@see MOST} or fewer it reads every later page. Where they number more, it reads them back from today a
 * span of days at a time, each span twice the one before, until it holds {@see MOST} of them or has passed the
 * first, so the newest are the ones shown, and the foot says they are the latest so many of how many. It keeps
 * those over and not canceled. It is drawn for a person who may list the sessions, and a refusal stands in the
 * card in its words.
 */
final class ProgramSessionsCard
{
    /** The largest page the API gives. */
    private const int PAGE = 200;

    /** The most sessions shown, five pages. */
    public const int MOST = 1000;

    /** The days of the first span read back from today where there are more than {@see MOST}. */
    private const int FIRST_SPAN_DAYS = 365;

    /** The most pages read of one span, a bound however many sessions it holds. */
    private const int MOST_PAGES = 50;

    /** @var ?PendingCall<SessionList> The first page, asked with the page's other reads. */
    private ?PendingCall $first = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the person may list the sessions.
     * @param  OrganizationTime  $organization  The organization's day, where the past ends.
     * @param  ClockInterface  $clock  Today.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
        private readonly OrganizationTime $organization,
        private readonly ClockInterface $clock,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Ask for the first page, with the count, where the person may list the sessions.
     *
     * @param  string  $programId  The program.
     */
    public function ask(string $programId): void
    {
        $this->first = $this->access->mayCall('listSessions') ? $this->page($programId, null, null, $this->today(), true) : null;
    }

    /**
     * The rows, newest first, their totals, each null where a count was not given, and how many past sessions
     * there are where more than the rows; a refusal fit to show; or null where the person may not list the sessions.
     *
     * @param  string  $programId  The program.
     * @return array{rows: list<array{id: string, startsAt: \DateTimeImmutable, instructors: string, registered: ?int, checkedIn: ?int, completed: ?int}>, totals: array{registered: ?int, checkedIn: ?int, completed: ?int}, of: ?int}|ShownRefusal|null
     */
    public function of(string $programId): array|ShownRefusal|null
    {
        if ($this->first === null) {
            return null;
        }
        $first = $this->first->answer();
        if ($first instanceof Refusal) {
            return $this->refusals->forPerson($first, 'listSessions');
        }
        $today = $this->today();
        $many = $first->nextCursor !== null && ($first->totalSize === null || $first->totalSize > self::MOST || $first->totalSizeIsMore === true);
        $read = $many ? $this->readBack($programId, $today, $first->items[0]->startsAt ?? null) : $this->readOn($programId, $first, $today);
        if ($read instanceof ShownRefusal) {
            return $read;
        }
        $past = array_values(array_filter($read, static fn (Session $session): bool => $session->over === true && $session->state !== SessionState::Canceled));
        usort($past, static fn (Session $one, Session $other): int => $other->startsAt <=> $one->startsAt);
        // Of every session counted, those read that are not over or canceled are no past session.
        $of = $many && $first->totalSize !== null ? $first->totalSize - (count($read) - count($past)) : null;
        $past = array_slice($past, 0, self::MOST);
        $rows = [];
        $totals = ['registered' => 0, 'checkedIn' => 0, 'completed' => 0];
        foreach ($past as $session) {
            $rows[] = [
                'id' => $session->id,
                'startsAt' => $session->startsAt,
                'instructors' => implode(', ', array_map(static fn (SessionInstructor $instructor): string => $instructor->name, $session->instructors ?? [])),
                'registered' => $session->registeredCount,
                'checkedIn' => $session->checkedInCount,
                'completed' => $session->completedCount,
            ];
            foreach (['registered' => $session->registeredCount, 'checkedIn' => $session->checkedInCount, 'completed' => $session->completedCount] as $count => $value) {
                $totals[$count] = $totals[$count] === null || $value === null ? null : $totals[$count] + $value;
            }
        }

        return ['rows' => $rows, 'totals' => $totals, 'of' => $of !== null && $of > count($rows) ? $of : null];
    }

    /**
     * Every session from the first page on, each later page read in turn.
     *
     * @param  string  $programId  The program.
     * @param  SessionList  $page  The first page.
     * @param  string  $today  The organization's day.
     * @return list<Session>|ShownRefusal
     */
    private function readOn(string $programId, SessionList $page, string $today): array|ShownRefusal
    {
        $sessions = $page->items;
        while ($page->nextCursor !== null) {
            $page = $this->page($programId, $page->nextCursor, null, $today, false)->answer();
            if ($page instanceof Refusal) {
                return $this->refusals->forPerson($page, 'listSessions');
            }
            array_push($sessions, ...$page->items);
        }

        return $sessions;
    }

    /**
     * The newest sessions, read back from today a span at a time, each span twice the one before, until
     * {@see MOST} of them are over or the span has passed the first session's day.
     *
     * @param  string  $programId  The program.
     * @param  string  $today  The organization's day.
     * @param  ?\DateTimeImmutable  $oldest  The start of the first session; null where none was given.
     * @return list<Session>|ShownRefusal
     */
    private function readBack(string $programId, string $today, ?\DateTimeImmutable $oldest): array|ShownRefusal
    {
        $zone = $this->organization->zone();
        $firstDay = $oldest?->setTimezone($zone)->format('Y-m-d') ?? $today;
        $until = new \DateTimeImmutable($today, $zone);
        $days = self::FIRST_SPAN_DAYS;
        $sessions = [];
        while (true) {
            $from = $until->modify('-'.($days - 1).' days');
            $cursor = null;
            for ($pages = 0; $pages < self::MOST_PAGES; $pages++) {
                $page = $this->page($programId, $cursor, $from->format('Y-m-d'), $until->format('Y-m-d'), false)->answer();
                if ($page instanceof Refusal) {
                    return $this->refusals->forPerson($page, 'listSessions');
                }
                array_push($sessions, ...$page->items);
                $cursor = $page->nextCursor;
                if ($cursor === null) {
                    break;
                }
            }
            $over = count(array_filter($sessions, static fn (Session $session): bool => $session->over === true && $session->state !== SessionState::Canceled));
            if ($over >= self::MOST || $from->format('Y-m-d') <= $firstDay) {
                return $sessions;
            }
            $until = $from->modify('-1 day');
            $days *= 2;
        }
    }

    /**
     * The organization's day today, where the past ends.
     */
    private function today(): string
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone())->format('Y-m-d');
    }

    /**
     * One page of the program's published and private sessions that started in a span of days.
     *
     * @param  string  $programId  The program.
     * @param  ?string  $cursor  The page; null for the first.
     * @param  ?string  $from  The span's first day; null for a span open before.
     * @param  string  $until  Its last day.
     * @param  bool  $counted  Whether the page carries how many the list holds.
     * @return PendingCall<SessionList>
     */
    private function page(string $programId, ?string $cursor, ?string $from, string $until, bool $counted): PendingCall
    {
        return $this->pool->listSessions(from: $from, until: $until, state: SessionState::Published->value.','.SessionState::Private->value, programId: $programId, cursor: $cursor, limit: self::PAGE, returnTotalSize: $counted ? true : null);
    }
}
