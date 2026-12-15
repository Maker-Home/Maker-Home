<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Support\PublicId;
use App\Support\Tasks\InstructorApplicationDetails;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Eloquent\Builder;

/**
 * The events role's task list of instructor applications (docs/design.md EVT-41, QUE-2, QUE-3): each open
 * application, about its person, since it was made, oldest first, with the program's name. It leaves by
 * itself when it is accepted, declined or withdrawn; nothing is stored to say it is in the task list. A page
 * is read in three statements however many applications it holds: the applications, their people and
 * their programs' names. While the migration that adds the applications is pending, it is empty.
 */
final readonly class InstructorApplicationsTaskList implements TaskListReader
{
    /**
     * @param  InstructorApplicationTables  $tables  Whether the applications are kept yet.
     */
    public function __construct(private InstructorApplicationTables $tables) {}

    /**
     * Every open application.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->tables->areThere() ? $this->getDetails(array_values($this->open()->orderBy('id')->get()->all())) : [];
    }

    /**
     * How many applications are open.
     */
    #[\Override]
    public function count(): int
    {
        return $this->tables->areThere() ? $this->open()->count() : 0;
    }

    /**
     * One application, while it is open.
     *
     * @param  PublicId  $recordId  The application's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->tables->areThere() ? ($this->getDetails(array_values($this->open()->where('public_id', $recordId->value)->get()->all()))[0] ?? null) : null;
    }

    /**
     * The open applications.
     *
     * @return Builder<InstructorApplication>
     */
    private function open(): Builder
    {
        return InstructorApplication::query()->whereNull('ended_at');
    }

    /**
     * The items of some applications, with their people and their programs' names each read in one
     * statement.
     *
     * @param  list<InstructorApplication>  $applications  The applications.
     * @return list<TaskDetails>
     */
    private function getDetails(array $applications): array
    {
        if ($applications === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorApplication $application): int => $application->person_id, $applications))))->get()->keyBy('id');
        $programs = Program::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorApplication $application): int => $application->program_id, $applications))))->pluck('name', 'id')->all();
        $items = [];
        foreach ($applications as $application) {
            $person = $people->get($application->person_id);
            $details = new InstructorApplicationDetails((string) ($programs[$application->program_id] ?? ''));
            $items[] = new TaskDetails(TaskRecordType::InstructorApplication, $application->publicId(), $person instanceof Person ? $person : null, $application->created_at->toDateTimeImmutable(), instructorApplication: $details);
        }

        return $items;
    }
}
