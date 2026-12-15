<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Instructor applications as they stand (docs/design.md EVT-41): one by its id, a person's open one for a
 * program or for each of some programs, and the pages of a list. It writes nothing.
 */
final readonly class InstructorApplicationReader
{
    /**
     * @param  CursorPager  $pager  Pages a list.
     */
    public function __construct(private CursorPager $pager) {}

    /**
     * An application by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?InstructorApplication
    {
        return InstructorApplication::query()->where('public_id', $publicId)->first();
    }

    /**
     * The open application a person has for a program; null for none.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $programKey  The program's row key.
     */
    public function openFor(int $personKey, int $programKey): ?InstructorApplication
    {
        return InstructorApplication::query()->where('person_id', $personKey)->where('program_id', $programKey)->whereNull('ended_at')->first();
    }

    /**
     * The open applications a person has for some programs, read in one statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, InstructorApplication> By the programs' row keys.
     */
    public function openForPrograms(int $personKey, array $programKeys): array
    {
        if ($programKeys === []) {
            return [];
        }
        $open = [];
        foreach (InstructorApplication::query()->where('person_id', $personKey)->whereIn('program_id', $programKeys)->whereNull('ended_at')->get()->all() as $application) {
            $open[$application->program_id] = $application;
        }

        return $open;
    }

    /**
     * Whether a person has any open application.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function hasOpen(int $personKey): bool
    {
        return InstructorApplication::query()->where('person_id', $personKey)->whereNull('ended_at')->exists();
    }

    /**
     * The name of the program an application is for, as a notice to a role names the application; null for
     * none.
     *
     * @param  string  $publicId  The application's public id.
     */
    public function programNameOf(string $publicId): ?string
    {
        $name = InstructorApplication::query()->join('programs', 'programs.id', '=', 'instructor_applications.program_id')->where('instructor_applications.public_id', $publicId)->value('programs.name');

        return is_string($name) ? $name : null;
    }

    /**
     * One page of a person's applications, or of everyone's, newest first.
     *
     * @param  ?Person  $person  The person; null for everyone's.
     * @param  ?int  $programKey  Only applications for this program; null for any.
     * @param  ?InstructorApplicationStatus  $status  Only applications of this status; null for any.
     * @param  PageRequest  $page  The page.
     * @return Page<InstructorApplication>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Person $person, ?int $programKey, ?InstructorApplicationStatus $status, PageRequest $page): Page|Refusal
    {
        $query = InstructorApplication::query()->orderByDesc('id');
        if ($person !== null) {
            $query->where('person_id', $person->id);
        }
        if ($programKey !== null) {
            $query->where('program_id', $programKey);
        }
        match ($status) {
            null => null,
            InstructorApplicationStatus::Open => $query->whereNull('ended_at'),
            default => $query->where('ended_as', $status->value),
        };

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<InstructorApplication>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
