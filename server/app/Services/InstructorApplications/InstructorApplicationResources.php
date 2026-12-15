<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Http\Resources\InstructorApplications\InstructorApplication as InstructorApplicationResource;
use App\Http\Resources\Reference;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Models\Programs\Program;

/**
 * The answers of instructor applications (docs/design.md EVT-41): each with its person, its program and its
 * status, for a page in two statements, or in none where the people and the programs are in hand.
 */
final readonly class InstructorApplicationResources
{
    /**
     * The answers for applications, in the order given, their people and programs read in one statement
     * each.
     *
     * @param  list<InstructorApplication>  $applications  The applications.
     * @return list<InstructorApplicationResource>
     *
     * @throws \LogicException When an application names a program not on record.
     */
    public function of(array $applications): array
    {
        if ($applications === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorApplication $application): int => $application->person_id, $applications))))->get()->keyBy('id')->all();
        $programs = Program::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorApplication $application): int => $application->program_id, $applications))))->get()->keyBy('id')->all();

        return $this->withKnown($applications, $people, $programs);
    }

    /**
     * The answers for applications, in the order given, with their people and programs handed in, so
     * nothing more is read.
     *
     * @param  list<InstructorApplication>  $applications  The applications.
     * @param  array<int, Person>  $people  Their people, by row key.
     * @param  array<int, Program>  $programs  Their programs, by row key.
     * @return list<InstructorApplicationResource>
     *
     * @throws \LogicException When an application names a program not handed in.
     */
    public function withKnown(array $applications, array $people, array $programs): array
    {
        return array_map(static function (InstructorApplication $application) use ($people, $programs): InstructorApplicationResource {
            $person = $people[$application->person_id] ?? null;
            $program = $programs[$application->program_id] ?? null;
            if (! $program instanceof Program) {
                throw new \LogicException('An instructor application names a program on record.');
            }

            return new InstructorApplicationResource(
                $application->publicId(),
                $person instanceof Person ? Reference::of($person) : null,
                Reference::of($program),
                $application->note,
                InstructorApplicationStatus::of($application->ended_as),
                $application->created_at,
                $application->ended_at,
            );
        }, $applications);
    }
}
