<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Enums\SessionRequests\SessionRequestStatus;
use App\Enums\Sessions\ProgramType;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\SessionRequests\SessionRequest;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Session requests as they stand (docs/design.md EVT-17): one by its id, a person's open one for a program,
 * how many open suggestions a person has, the session of a program that is coming, and the pages of a list.
 * A coming session is a published session of the program, not canceled and not private, that has not
 * started. It writes nothing.
 */
final readonly class SessionRequestReader
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  SessionDays  $days  The time now.
     * @param  CursorPager  $pager  Pages a list.
     */
    public function __construct(
        private SessionDays $days,
        private CursorPager $pager,
    ) {}

    /**
     * A request by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?SessionRequest
    {
        return SessionRequest::query()->where('public_id', $publicId)->first();
    }

    /**
     * The open request a person has for a program; null for none.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $programKey  The program's row key.
     */
    public function openFor(int $personKey, int $programKey): ?SessionRequest
    {
        return SessionRequest::query()->where('person_id', $personKey)->where('program_id', $programKey)->whereNull('ended_at')->first();
    }

    /**
     * The open request a person has for each of some programs, in one statement; a program they have none
     * for is left out.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, SessionRequest> By the programs' row keys.
     */
    public function openForPrograms(int $personKey, array $programKeys): array
    {
        if ($programKeys === []) {
            return [];
        }
        $found = [];
        foreach (SessionRequest::query()->where('person_id', $personKey)->whereIn('program_id', $programKeys)->whereNull('ended_at')->get() as $request) {
            $found[(int) $request->program_id] = $request;
        }

        return $found;
    }

    /**
     * How many open suggestions a person has that are not yet put under a program.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function openSuggestionCount(int $personKey): int
    {
        return SessionRequest::query()->where('person_id', $personKey)->whereNull('program_id')->whereNull('ended_at')->count();
    }

    /**
     * Whether a person has ever suggested a class of a name.
     *
     * @param  int  $personKey  The person's row key.
     * @param  string  $name  The name, as typed.
     */
    public function hasSuggested(int $personKey, string $name): bool
    {
        return SessionRequest::query()->where('person_id', $personKey)->where('suggested_name', $name)->exists();
    }

    /**
     * The coming session of a program that starts first; null for none.
     *
     * @param  int  $programKey  The program's row key.
     */
    public function comingClassOf(int $programKey): ?Session
    {
        return $this->comingClassesOf([$programKey])[$programKey] ?? null;
    }

    /**
     * The coming session of each of some programs that starts first, in one statement; a program with none is
     * left out.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, Session> By the programs' row keys.
     */
    public function comingClassesOf(array $programKeys): array
    {
        return $this->firstOf($this->comingClasses(), $programKeys);
    }

    /**
     * The coming session of each of some programs, a class's or an event's, that starts first, in one
     * statement; a program with none is left out (EVT-20).
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, Session> By the programs' row keys.
     */
    public function comingSessionsOf(array $programKeys): array
    {
        return $this->firstOf($this->comingSessions(), $programKeys);
    }

    /**
     * Of some coming sessions, the one of each program that starts first.
     *
     * @param  Builder<Session>  $coming  The coming sessions.
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, Session> By the programs' row keys; a program with none is left out.
     */
    private function firstOf(Builder $coming, array $programKeys): array
    {
        if ($programKeys === []) {
            return [];
        }
        $found = [];
        foreach ($coming->whereIn('sessions.program_id', $programKeys)->selectRaw('distinct on (sessions.program_id) sessions.*')
            ->orderBy('sessions.program_id')->orderBy('sessions.starts_at')->orderBy('sessions.id')->get() as $session) {
            $found[(int) $session->program_id] = $session;
        }

        return $found;
    }

    /**
     * The coming sessiones, as a query a list of programs can also ask whether one exists in: published
     * classes of a program, not canceled and not private, that have not started.
     *
     * @return Builder<Session>
     */
    public function comingClasses(): Builder
    {
        return $this->ofClasses($this->comingSessions());
    }

    /**
     * The coming sessions of any program, a class's or an event's: published, not canceled and not
     * private, that have not started (EVT-20).
     *
     * @return Builder<Session>
     */
    public function comingSessions(): Builder
    {
        $now = $this->days->now()->format(self::MOMENT_FORMAT);

        return $this->shown()->where('sessions.starts_at', '>', $now);
    }

    /**
     * The started sessiones, as a query a list of programs can also read the last of: published classes of
     * a program, not canceled and not private, that have started (EVT-17).
     *
     * @return Builder<Session>
     */
    public function startedClasses(): Builder
    {
        return $this->ofClasses($this->startedSessions());
    }

    /**
     * The started sessions of any program, a class's or an event's: published, not canceled and not
     * private, that have started (EVT-20).
     *
     * @return Builder<Session>
     */
    public function startedSessions(): Builder
    {
        $now = $this->days->now()->format(self::MOMENT_FORMAT);

        return $this->shown()->where('sessions.starts_at', '<=', $now);
    }

    /**
     * The sessions shown on a program: published, not canceled and not private.
     *
     * @return Builder<Session>
     */
    private function shown(): Builder
    {
        return Session::query()->whereNotNull('sessions.published_at')->whereNull('sessions.canceled_at')->where('sessions.private', false);
    }

    /**
     * Some sessions narrowed to those of a program that is a class.
     *
     * @param  Builder<Session>  $sessions  The sessions.
     * @return Builder<Session>
     */
    private function ofClasses(Builder $sessions): Builder
    {
        return $sessions->whereIn('sessions.program_id', Program::query()->select('id')->where('type', ProgramType::ClassProgram->value));
    }

    /**
     * Whether a session is a coming session of a class: published, not canceled, not private, and not
     * started.
     *
     * @param  Session  $session  The session.
     */
    public function isComingClass(Session $session): bool
    {
        if ($session->published_at === null || $session->canceled_at !== null || $session->private) {
            return false;
        }

        return $session->starts_at > $this->days->now();
    }

    /**
     * The open requests for a program, oldest first.
     *
     * @param  int  $programKey  The program's row key.
     * @return list<SessionRequest>
     */
    public function openForProgram(int $programKey): array
    {
        return array_values(SessionRequest::query()->where('program_id', $programKey)->whereNull('ended_at')->orderBy('id')->get()->all());
    }

    /**
     * The requests a class's publishing ended, oldest first.
     *
     * @param  Session  $session  The class.
     * @return list<SessionRequest>
     */
    public function scheduledBy(Session $session): array
    {
        return array_values(SessionRequest::query()->where('session_id', $session->id)->orderBy('id')->get()->all());
    }

    /**
     * One page of a person's requests, or of everyone's, newest first.
     *
     * @param  ?Person  $person  The person; null for everyone's.
     * @param  ?int  $programKey  Only requests for this program; null for any.
     * @param  ?SessionRequestStatus  $status  Only requests of this status; null for any.
     * @param  ?bool  $suggestion  Only suggestions, or only asks for a program; null for both.
     * @param  PageRequest  $page  The page.
     * @param  ?list<int>  $areaKeys  Only the suggestions that name one of these areas, for a steward; null for every request.
     * @return Page<SessionRequest>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Person $person, ?int $programKey, ?SessionRequestStatus $status, ?bool $suggestion, PageRequest $page, ?array $areaKeys = null): Page|Refusal
    {
        $query = SessionRequest::query()->orderByDesc('id');
        if ($areaKeys !== null) {
            $query->whereIn('area_id', $areaKeys === [] ? [0] : $areaKeys);
        }
        if ($person !== null) {
            $query->where('person_id', $person->id);
        }
        if ($programKey !== null) {
            $query->where('program_id', $programKey);
        }
        match ($status) {
            null => null,
            SessionRequestStatus::Open => $query->whereNull('ended_at'),
            default => $query->where('ended_as', $status->value),
        };
        match ($suggestion) {
            null => null,
            true => $query->whereNotNull('suggested_name'),
            false => $query->whereNull('suggested_name'),
        };

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<SessionRequest>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
