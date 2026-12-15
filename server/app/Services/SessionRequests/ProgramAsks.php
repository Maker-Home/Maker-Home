<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Resources\Programs\ProgramMissing;
use App\Http\Resources\Programs\ProgramYours;
use App\Http\Resources\Programs\ProgramYoursInstructor;
use App\Models\Programs\Program;
use App\Models\SessionRequests\SessionRequest;
use App\Services\InstructorApplications\ProgramApplications;
use App\Services\Sessions\ProgramAudiences;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;

/**
 * What each of some programs is to the caller's own person (docs/design.md EVT-17, POR-8): their open
 * request for it, and whether asking for it would be taken now, decided by the one function asking is
 * decided by ({@see SessionRequests::programAskRefusal()}), with whether the caller is a member asked once,
 * as asking asks it. A token whose scope asking does not take is told it may not ask, with the refusal
 * asking would give it. Whether they are on each program's list of instructors, and active
 * for it, and whether each needs more instructors, are handed in, and with them their open instructor
 * application for each and whether they may apply is worked out by {@see ProgramApplications} (EVT-41). A
 * whole page is read in a fixed number of statements.
 */
final readonly class ProgramAsks
{
    /**
     * The scopes asking for a class takes, which its operation declares (`requestSession`).
     *
     * @var list<TokenScope>
     */
    public const array ASKING_SCOPES = [TokenScope::Everything];

    /**
     * @param  SessionRequests  $requests  The one decision of asking.
     * @param  SessionRequestReader  $reader  The person's open requests.
     * @param  SessionRequestResources  $resources  Each open request as its operations give it.
     * @param  ProgramAudiences  $audiences  Whether the caller is a member now.
     * @param  PersonRepository  $people  The caller's person.
     * @param  ProgramApplications  $applying  Their open instructor application for each, and whether they may apply.
     */
    public function __construct(
        private SessionRequests $requests,
        private SessionRequestReader $reader,
        private SessionRequestResources $resources,
        private ProgramAudiences $audiences,
        private PersonRepository $people,
        private ProgramApplications $applying,
    ) {}

    /**
     * What each program is to the caller's person.
     *
     * @param  list<Program>  $programs  The programs, saved.
     * @param  Caller  $caller  Who is calling.
     * @param  array<int, mixed>  $coming  By the row keys of the programs that have a class coming ({@see SessionRequestReader::comingClassesOf()}).
     * @param  array<int, bool>  $instructing  By the row keys of the programs on whose list of instructors the caller's person is, whether they are active for each.
     * @return array<int, ProgramYours> By the programs' row keys; empty for a caller with no person.
     */
    public function of(array $programs, Caller $caller, array $coming, array $instructing): array
    {
        $person = $caller->personId === null || $programs === [] ? null : $this->people->find($caller->personId->value);
        if ($person === null) {
            return [];
        }
        $notMember = $this->audiences->viewerOf($caller)->excluded;
        $outOfScope = TokenChoice::admits($caller, Permission::EventsSessionRequestMineCreate, true, ...self::ASKING_SCOPES) ? null : StandardRefusals::scopeExcludes();
        $open = $this->reader->openForPrograms($person->id, array_values(array_unique(array_map(static fn (Program $program): int => $program->id, $programs))));
        $answered = array_combine(array_keys($open), $this->resources->of(array_values($open)));
        $applying = $this->applying->of($programs, $caller, $person, $notMember, $instructing);
        $yours = [];
        foreach ($programs as $program) {
            $refusal = $outOfScope ?? $this->requests->programAskRefusal($notMember, $program, isset($coming[$program->id]), ($open[$program->id] ?? null) instanceof SessionRequest);
            $yours[$program->id] = new ProgramYours(
                $answered[$program->id] ?? null,
                $refusal === null,
                $refusal === null ? null : new ProgramMissing($refusal->code, $refusal->message),
                isset($instructing[$program->id]) ? new ProgramYoursInstructor($instructing[$program->id]) : null,
                isset($applying[$program->id]) ? $applying[$program->id]->application : null,
                isset($applying[$program->id]) && $applying[$program->id]->mayApply,
            );
        }

        return $yours;
    }
}
