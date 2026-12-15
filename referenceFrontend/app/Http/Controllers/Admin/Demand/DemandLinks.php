<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The addresses a tab of the Demand page leads a program's, a class's or a person's name to, for the person
 * who may open that page: a program's where they may open programs, a class's where they may see every
 * session, a person's where they may open people. A name with no address is drawn as plain words. A
 * record's name is not a control, so it is not drawn disabled (docs/codingStandards.md, Pages).
 */
final readonly class DemandLinks
{
    /**
     * @param  CurrentPerson  $access  What the person may do.
     * @param  UrlGenerator  $urls  Each page's address.
     */
    public function __construct(private CurrentPerson $access, private UrlGenerator $urls) {}

    /**
     * The address of each program's page, by its id; none where the person may not open programs: the page's
     * readProgram is public, and answers what an admin's page draws only to a holder of what
     * readProgramNeighbors asks.
     *
     * @param  list<?string>  $programIds  The programs a tab names, null for a row that names none.
     * @return array<string, string>
     */
    public function programs(array $programIds): array
    {
        if (! $this->access->mayCall('readProgramNeighbors')) {
            return [];
        }
        $links = [];
        foreach (array_filter($programIds, static fn (?string $programId): bool => $programId !== null) as $programId) {
            $links[$programId] = $this->urls->route('admin.programs.show', ['programId' => $programId]);
        }

        return $links;
    }

    /**
     * The address of each class's page, by its id; none where the person may not see every session: the
     * page's readSession is public, and answers what an admin's page draws only to a holder of what
     * readSessionNeighbors asks.
     *
     * @param  list<?string>  $sessionIds  The classes a tab names, null for a row that names none.
     * @return array<string, string>
     */
    public function classes(array $sessionIds): array
    {
        if (! $this->access->mayCall('readSessionNeighbors')) {
            return [];
        }
        $links = [];
        foreach (array_filter($sessionIds, static fn (?string $sessionId): bool => $sessionId !== null) as $sessionId) {
            $links[$sessionId] = $this->urls->route('admin.sessions.show', ['sessionId' => $sessionId]);
        }

        return $links;
    }

    /**
     * The address of each person's page, by their id; left out where the signed-in person may not open that person's page ({@see CurrentPerson::mayOpenPerson()}).
     *
     * @param  list<?string>  $personIds  The people a tab names, null for a row that names nobody.
     * @return array<string, string>
     */
    public function people(array $personIds): array
    {
        $links = [];
        foreach (array_filter($personIds, fn (?string $personId): bool => $personId !== null && $this->access->mayOpenPerson($personId)) as $personId) {
            $links[$personId] = $this->urls->route('admin.people.show', ['personId' => $personId]);
        }

        return $links;
    }
}
