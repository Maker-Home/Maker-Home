<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Http\Resources\SessionRequests\SessionSummary;
use App\Models\Programs\Program;

/**
 * The next session of each of some programs (docs/design.md EVT-17, CERT-8): its coming session that starts
 * first ({@see SessionRequestReader::comingClassOf()}), by its id, its program's name and its start. A program's answer and a certification's refresher both give it so, read for a whole list
 * in two statements whatever its length.
 */
final readonly class NextSessions
{
    /**
     * @param  SessionRequestReader  $sessionRequests  Each program's coming class.
     */
    public function __construct(
        private SessionRequestReader $sessionRequests,
    ) {}

    /**
     * The next session of each program.
     *
     * @param  list<Program>  $programs  The programs, saved.
     * @return array<int, SessionSummary> By the programs' row keys; a program with no class coming is left out.
     */
    public function of(array $programs): array
    {
        $coming = $this->sessionRequests->comingClassesOf(array_values(array_unique(array_map(static fn (Program $program): int => $program->id, $programs))));
        if ($coming === []) {
            return [];
        }
        $next = [];
        foreach ($programs as $program) {
            $session = $coming[$program->id] ?? null;
            if ($session !== null) {
                $next[$program->id] = new SessionSummary($session->publicId(), $program->name, $session->starts_at);
            }
        }

        return $next;
    }
}
