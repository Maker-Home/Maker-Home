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
 * course or for each of some courses, and the pages of a list. It writes nothing.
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
     * The open application a person has for a course; null for none.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $courseKey  The course's row key.
     */
    public function openFor(int $personKey, int $courseKey): ?InstructorApplication
    {
        return InstructorApplication::query()->where('person_id', $personKey)->where('course_id', $courseKey)->whereNull('ended_at')->first();
    }

    /**
     * The open applications a person has for some courses, read in one statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, InstructorApplication> By the courses' row keys.
     */
    public function openForCourses(int $personKey, array $courseKeys): array
    {
        if ($courseKeys === []) {
            return [];
        }
        $open = [];
        foreach (InstructorApplication::query()->where('person_id', $personKey)->whereIn('course_id', $courseKeys)->whereNull('ended_at')->get()->all() as $application) {
            $open[$application->course_id] = $application;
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
     * The name of the course an application is for, as a notice to a role names the application; null for
     * none.
     *
     * @param  string  $publicId  The application's public id.
     */
    public function courseNameOf(string $publicId): ?string
    {
        $name = InstructorApplication::query()->join('courses', 'courses.id', '=', 'instructor_applications.course_id')->where('instructor_applications.public_id', $publicId)->value('courses.name');

        return is_string($name) ? $name : null;
    }

    /**
     * One page of a person's applications, or of everyone's, newest first.
     *
     * @param  ?Person  $person  The person; null for everyone's.
     * @param  ?int  $courseKey  Only applications for this course; null for any.
     * @param  ?InstructorApplicationStatus  $status  Only applications of this status; null for any.
     * @param  PageRequest  $page  The page.
     * @return Page<InstructorApplication>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Person $person, ?int $courseKey, ?InstructorApplicationStatus $status, PageRequest $page): Page|Refusal
    {
        $query = InstructorApplication::query()->orderByDesc('id');
        if ($person !== null) {
            $query->where('person_id', $person->id);
        }
        if ($courseKey !== null) {
            $query->where('course_id', $courseKey);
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
