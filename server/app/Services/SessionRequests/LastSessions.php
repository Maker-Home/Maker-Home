<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Http\Resources\SessionRequests\SessionSummary;
use App\Models\Programs\Program;

/**
 * The last session of each of some programs, a class or an event (docs/design.md EVT-17, EVT-20): of its
 * started sessions ({@see SessionRequestReader::startedSessions()}), the one that started last, by its id, its
 * program's name and that start. It mirrors {@see NextSessions}, and a whole page of programs is read in one
 * statement whatever its length.
 */
final readonly class LastSessions
{
    /**
     * @param  SessionRequestReader  $sessionRequests  Each program's started sessions.
     */
    public function __construct(
        private SessionRequestReader $sessionRequests,
    ) {}

    /**
     * The last session of each program.
     *
     * @param  list<Program>  $programs  The programs, saved.
     * @return array<int, SessionSummary> By the programs' row keys; a program with no session started is left out.
     */
    public function of(array $programs): array
    {
        $keys = array_values(array_unique(array_map(static fn (Program $program): int => $program->id, $programs)));
        if ($keys === []) {
            return [];
        }
        $started = [];
        foreach ($this->sessionRequests->startedSessions()->whereIn('sessions.program_id', $keys)
            ->selectRaw('distinct on (sessions.program_id) sessions.*')
            ->orderBy('sessions.program_id')->orderByDesc('sessions.starts_at')->orderByDesc('sessions.id')->get() as $session) {
            $started[(int) $session->program_id] = $session;
        }
        $last = [];
        foreach ($programs as $program) {
            $session = $started[$program->id] ?? null;
            if ($session !== null) {
                $last[$program->id] = new SessionSummary($session->publicId(), $program->name, $session->starts_at);
            }
        }

        return $last;
    }
}
