<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Contracts\Sessions\ProgramInstructorList;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\InstructorApplications\ProgramApplying;
use App\Support\Refusal;

/**
 * What each of some programs is to the caller's own person as one who may apply to teach it (docs/design.md
 * EVT-41, POR-12): their open instructor application for it, and whether applying would be taken now,
 * decided by the one function applying is decided by ({@see InstructorApplications::applyRefusal()}). A
 * token whose scope applying does not take may not apply. Whether they are a member,
 * on each program's list of instructors, and whether each program needs more instructors, are handed in. A
 * whole page is read in two statements at most: their open applications for the page's programs, and, for
 * a person who is not a member and is on some program's list, whether one of those programs is in use.
 * While the migration that adds the applications is pending, they have none.
 */
final readonly class ProgramApplications
{
    /**
     * The scopes applying to teach takes, which its operation declares (`applyToTeach`).
     *
     * @var list<TokenScope>
     */
    public const array APPLYING_SCOPES = [TokenScope::Everything];

    /**
     * @param  InstructorApplications  $applications  The one decision of applying.
     * @param  InstructorApplicationReader  $reader  The person's open applications.
     * @param  InstructorApplicationResources  $resources  Each open application as its operations give it.
     * @param  InstructorApplicationTables  $tables  Whether the applications are kept yet.
     * @param  ProgramInstructorList  $instructors  Whether the person is on the list of a program in use.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationReader $reader,
        private InstructorApplicationResources $resources,
        private InstructorApplicationTables $tables,
        private ProgramInstructorList $instructors,
    ) {}

    /**
     * What each program is to the caller's person.
     *
     * @param  list<Program>  $programs  The programs, saved.
     * @param  Caller  $caller  Who is calling, whose token's scope is asked.
     * @param  Person  $person  The caller's own person.
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal with code `audienceExcludes` that names the members.
     * @param  array<int, bool>  $instructing  By the row keys of the programs, retired ones included, on whose list of instructors the person is.
     * @return array<int, ProgramApplying> By the programs' row keys.
     */
    public function of(array $programs, Caller $caller, Person $person, ?Refusal $notMember, array $instructing): array
    {
        if ($programs === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Program $program): int => $program->id, $programs)));
        $open = $this->tables->areThere() ? $this->reader->openForPrograms($person->id, $keys) : [];
        $byKey = [];
        foreach ($programs as $program) {
            $byKey[$program->id] = $program;
        }
        $answered = $open === [] ? [] : array_combine(array_keys($open), $this->resources->withKnown(array_values($open), [$person->id => $person], $byKey));
        $inScope = TokenChoice::admits($caller, Permission::EventsInstructorApplicationMineCreate, true, ...self::APPLYING_SCOPES);
        // Only a person who is not a member is asked whether they teach a program in use, and only where they are on some list.
        $teachesAny = $notMember !== null && $instructing !== [] && $this->instructors->hasSchedulableProgram($person->id);
        $applying = [];
        foreach ($programs as $program) {
            $refusal = $this->applications->applyRefusal($notMember, $teachesAny, $program, isset($instructing[$program->id]), isset($open[$program->id]));
            $applying[$program->id] = new ProgramApplying($answered[$program->id] ?? null, $inScope && $refusal === null);
        }

        return $applying;
    }
}
