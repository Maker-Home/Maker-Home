<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Certifications\Certifications;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A program's list of instructors (docs/design.md CERT-11, EVT-11): the people who hold the certification
 * the program names for its teachers, current or due for renewal, worked out each time from their holdings
 * and kept in no list of its own (P6). Adding a person grants it by hand, and taking one off revokes it,
 * each through the certifications part's own grant and revocation ({@see CertificationRepository}), which asks
 * of the caller what granting and revoking ask.
 *
 * The certification is made with the first instructor added, named "Instructor: " and the program's name,
 * in the area the certifications the program grants share (CERT-11, {@see Certifications::placeForTeachers()}),
 * and is an ordinary certification from then on, but for its area, which follows what the program grants. The program's row is taken for update before it is read,
 * so two additions at once take turns and the certification is made once. A person taken off the list
 * stays on the classes they are named on. A retired program takes nobody new, and a person is still taken
 * off it. Who is on the list is answered to the events part by {@see ProgramInstructorCheck}.
 *
 * Of the people on the list, those chosen are active for the program ({@see ProgramActiveInstructors}): a
 * person added is active at once, one taken off is active no more, and in between the instructor or an
 * admin marks them active or not active.
 */
final readonly class ProgramInstructors
{
    /** Why a person's holding ends when they are taken off the list. */
    public const string REMOVED_REASON = "Taken off the program's instructors";

    /** What the name of the certification of a program's teachers starts with. */
    private const string NAME_START = 'Instructor: ';

    /** The longest name a certification has. */
    private const int NAME_MAX = 100;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each change runs in. Its default connection is asked at each call.
     * @param  CertificationRepository  $grants  Defines, grants and revokes the certification, and says who holds it.
     * @param  ProgramActiveInstructors  $active  Who on the list is active for the program.
     * @param  Certifications  $certifications  Places the certification, once made, in its area.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CertificationRepository $grants,
        private ProgramActiveInstructors $active,
        private Certifications $certifications,
    ) {}

    /**
     * One page of a program's instructors, by name, of those a caller may be shown: the others are left
     * out before the page is cut, so neither a count nor an empty page tells of them.
     *
     * @param  Program  $program  The program.
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(list<Person>): list<Person>  $shown  Of every instructor, those the page may show.
     * @return Page<Person>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Program $program, PageRequest $page, \Closure $shown): Page|Refusal
    {
        if ($program->instructor_certification_id === null) {
            return $page->cursor === null ? Page::empty($page) : StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this list gave out.']);
        }

        return $this->grants->listHoldersPage($program->instructor_certification_id, $page, $shown);
    }

    /**
     * How many instructors each of some programs has of those a caller may be shown, as the page of them
     * would give them over every page, so the number tells of nobody left out (CERT-11): the holders of
     * every program's certification for its teachers are read in one statement, and asked about together.
     *
     * @param  list<Program>  $programs  The programs.
     * @param  \Closure(list<Person>): list<Person>  $shown  Of some people, those the caller may be shown.
     * @return array<int, int> By the programs' row keys; 0 for a program with none.
     */
    public function countsOf(array $programs, \Closure $shown): array
    {
        $certifications = [];
        foreach ($programs as $program) {
            if ($program->instructor_certification_id !== null) {
                $certifications[] = $program->instructor_certification_id;
            }
        }
        $holders = $this->grants->listHoldersByCertification($certifications);
        $everyone = [];
        foreach ($holders as $people) {
            foreach ($people as $person) {
                $everyone[$person->id] = $person;
            }
        }
        $kept = array_map(static fn (Person $person): int => $person->id, $shown(array_values($everyone)));
        $counts = [];
        foreach ($programs as $program) {
            $listed = $program->instructor_certification_id === null ? [] : $holders[$program->instructor_certification_id] ?? [];
            $counts[$program->id] = count(array_filter($listed, static fn (Person $person): bool => in_array($person->id, $kept, true)));
        }

        return $counts;
    }

    /**
     * Add a person to a program's instructors, granting them its certification by hand and making the
     * certification first where the program names none, and makes them active for the program, a renewal of
     * a holding that had ended among them. A person on the list already is left as they are, active or not.
     * The caller has its actor set.
     *
     * @param  ?Caller  $caller  Who is calling, who must be allowed to grant the certification, and to define one where it is yet to be made; null for a part that asks no caller, such as the samples.
     * @param  Program  $program  The program; it is given the certification it names after the addition.
     * @param  Person  $person  Who is added.
     * @return true|Refusal A refusal with code `permissionMissing` or `secondFactorNeeded` for a caller who
     *                      may not grant it or define it; `unknownReference` naming `programId` for a
     *                      retired program; `notAClass` for a session, which has no list of instructors; `notFound` where the certification it names is deleted; or
     *                      what the grant refuses:
     *                      `renewalMethodNotAllowed`, or for an instructor
     *                      certification that carries permissions `ownRecord` or `permissionNotHeld`,
     *                      so only a person who holds them by a role adds an instructor (CERT-11).
     */
    public function add(?Caller $caller, Program $program, Person $person): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($caller, $program, $person): true|Refusal {
            $locked = Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
            if ($locked->retired_at !== null) {
                return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', 'programId names a retired program, which takes no new instructor.', ['programId' => 'No program in use has that id.']);
            }
            // A session has no list of instructors: its sessions' hosts are anyone on the roll (EVT-1, EVT-11).
            $notAClass = ClassOnly::ofProgram($locked);
            if ($notAClass !== null) {
                return $notAClass;
            }
            $certification = $locked->instructor_certification_id === null ? null : $this->grants->findForUpdate($locked->instructor_certification_id);
            if ($locked->instructor_certification_id !== null && $certification === null) {
                return StandardRefusals::notFound();
            }
            if ($certification === null) {
                $may = $caller === null ? true : $this->grants->checkCreateAndGrant($caller);
                if ($may instanceof Refusal) {
                    return $may;
                }
                $certification = $this->grants->create(mb_substr(self::NAME_START.$locked->name, 0, self::NAME_MAX));
                $locked->instructor_certification_id = $certification->id;
                $locked->save();
                if ($this->certifications->placeForTeachers($locked->id)) {
                    $certification->refresh();
                }
            }
            $program->instructor_certification_id = $certification->id;
            if ($this->grants->listHolders($certification->id, [$person->id]) !== []) {
                return true;
            }
            $granted = $this->grants->grant($caller, $person, $certification);
            if ($granted instanceof Refusal) {
                return $granted;
            }
            $this->active->make($locked->id, $person->id);

            return true;
        });
    }

    /**
     * Take a person off a program's instructors: their holding of its certification ends, as a revocation
     * with the reason {@see self::REMOVED_REASON}, and they are active for it no more. The caller has its
     * actor set.
     *
     * @param  Caller  $caller  Who is calling, who must be allowed to revoke the certification.
     * @param  Program  $program  The program.
     * @param  Person  $person  Who is taken off.
     * @return true|Refusal A refusal with code `notFound` for a person not on the list, or
     *                      `permissionMissing` or `secondFactorNeeded` for a caller who may not revoke it.
     */
    public function remove(Caller $caller, Program $program, Person $person): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($caller, $program, $person): true|Refusal {
            $certification = $program->instructor_certification_id === null ? null : ($this->grants->getByKeys([$program->instructor_certification_id])[$program->instructor_certification_id] ?? null);
            if ($certification === null) {
                return StandardRefusals::notFound();
            }
            $revoked = $this->grants->revoke($caller, $person, $certification, self::REMOVED_REASON);
            if ($revoked instanceof Refusal) {
                return $revoked;
            }
            if (! $revoked) {
                return StandardRefusals::notFound();
            }
            $this->active->end($program->id, $person->id);

            return true;
        });
    }

    /**
     * Mark a person on a program's list active or not active for it (CERT-11). The program's row is taken
     * for update first, as an addition takes it. Left out, or as it stands already, nothing changes. It
     * announces nothing and tells nobody. The caller has its actor set.
     *
     * @param  Program  $program  The program.
     * @param  Person  $person  Who is marked.
     * @param  ?bool  $active  Whether they are to be active; null leaves it as it stands.
     * @return bool|Refusal Whether they are active now, or a refusal with code `notFound` for a person not on the list.
     */
    public function change(Program $program, Person $person, ?bool $active): bool|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($program, $person, $active): bool|Refusal {
            $locked = Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
            if ($locked->instructor_certification_id === null || $this->grants->listHolders($locked->instructor_certification_id, [$person->id]) === []) {
                return StandardRefusals::notFound();
            }
            $now = $this->active->activeAmong($locked->id, [$person->id]) !== [];
            if ($active === null || $active === $now) {
                return $now;
            }
            if ($active) {
                $this->active->make($locked->id, $person->id);
            } else {
                $this->active->end($locked->id, $person->id);
            }

            return $active;
        });
    }

    /**
     * Whether a person is on a program's list of instructors: they hold the certification it names for its
     * instructors.
     *
     * @param  Program  $program  The program.
     * @param  Person  $person  The person.
     */
    public function lists(Program $program, Person $person): bool
    {
        return $program->instructor_certification_id !== null && $this->grants->listHolders($program->instructor_certification_id, [$person->id]) !== [];
    }

    /**
     * Which of some people on a program's list are active for it, read in one statement.
     *
     * @param  Program  $program  The program.
     * @param  list<Person>  $people  People on its list.
     * @return list<int> The row keys of those active.
     */
    public function activeOf(Program $program, array $people): array
    {
        return $this->active->activeAmong($program->id, array_map(static fn (Person $person): int => $person->id, $people));
    }
}
