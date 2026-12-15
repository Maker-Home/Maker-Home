<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Sessions\ProgramInstructorList;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\InstructorApplications\InstructorApplicationReader;
use App\Services\InstructorApplications\InstructorApplications;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;

/**
 * The chapter of instructor applications (docs/design.md EVT-41, CERT-11), made at the real now through
 * the programs and the instructor applications parts, as an admin and a member would: the first of the
 * set's programs in use with nobody active for it is given one active instructor; the next such program is
 * given one instructor, who is then marked not active; and the first sample member who signs in applies to
 * teach the first three programs in use that they may apply for, each left open for an admin to answer. A person
 * on a program's list already is given no program more, and a person with three applications open is given
 * none more, so a second load on the same day adds nothing.
 */
final readonly class InstructorApplicationSamples implements SampleChapter
{
    /** The roster number of the sample member who is the one active instructor of a program, one of the small set. */
    private const int ACTIVE_TEACHER = 4;

    /** The roster number of the sample member who is the one instructor of a program, and not active for it, one of the small set. */
    private const int RESTING_TEACHER = 67;

    /** The roster number of the sample member who applies to teach, the first sample member who signs in, a member in good standing. */
    private const int APPLICANT = 0;

    /** How many programs the sample member applies to teach. */
    private const int APPLICATIONS = 3;

    /** What the sample member says they know of the program. */
    private const string NOTE = 'I have used this machine at home for years and helped friends learn it.';

    /**
     * @param  InstructorApplications  $applications  Makes the application.
     * @param  InstructorApplicationReader  $reader  The applications open already.
     * @param  Programs  $programs  Each program's record.
     * @param  ProgramInstructors  $programInstructors  Puts a person on a program's list, and marks them not active.
     * @param  ProgramInstructorList  $lists  Who is on a program's list, and active for it.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationReader $reader,
        private Programs $programs,
        private ProgramInstructors $programInstructors,
        private ProgramInstructorList $lists,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructorApplications';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'instructor applications';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Give a program its one active instructor and another its one instructor not active, and apply to teach
     * a program that needs more instructors.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $inUse = [];
        foreach (array_values($context->programs) as $details) {
            $program = $this->programs->record($details->id);
            if ($program !== null && $program->retired_at === null) {
                $inUse[] = $program;
            }
        }
        $made = 0;
        $made += $this->teacher($inUse, $context->people[self::ACTIVE_TEACHER] ?? null, true);
        $made += $this->teacher($inUse, $context->people[self::RESTING_TEACHER] ?? null, false);
        $applicant = $context->people[self::APPLICANT] ?? null;
        if ($applicant === null) {
            return $made;
        }
        $applied = count($this->reader->openForPrograms($applicant->id, array_map(static fn (Program $program): int => $program->id, $inUse)));
        foreach ($inUse as $program) {
            if ($applied >= self::APPLICATIONS) {
                break;
            }
            // The sample member is a member in good standing, so the refusal that names the members is not theirs.
            if ($this->applications->apply($applicant, $program->public_id, self::NOTE, null) instanceof InstructorApplication) {
                $applied++;
                $made++;
            }
        }

        return $made;
    }

    /**
     * Put a person on the list of the first program in use that nobody is active for, active or marked not
     * active; one on a program's list already is left as they are.
     *
     * @param  list<Program>  $inUse  The set's programs in use, in the set's order.
     * @param  ?Person  $person  The person; null where the load has none.
     * @param  bool  $active  Whether they stay active.
     * @return int How many were put on a list: one or none.
     */
    private function teacher(array $inUse, ?Person $person, bool $active): int
    {
        if ($person === null || $this->lists->listPrograms($person->id) !== []) {
            return 0;
        }
        foreach ($inUse as $program) {
            if ($this->lists->listActiveInstructors($program->id) !== [] || $this->lists->listInstructors($program->id, [$person->id]) !== []) {
                continue;
            }
            if ($this->programInstructors->add(null, $program, $person) !== true) {
                return 0;
            }
            if (! $active) {
                $this->programInstructors->change($program, $person, false);
            }

            return 1;
        }

        return 0;
    }
}
