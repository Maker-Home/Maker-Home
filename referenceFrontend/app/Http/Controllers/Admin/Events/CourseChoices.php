<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CourseList;
use App\ApiClient\PendingCall;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The courses the list of events and the list of people are filtered by (docs/design.md ADM-1, listCourses):
 * the API's, asked only of a person who may see courses, up to the largest page it gives.
 */
#[Scoped]
final class CourseChoices implements RecordChoices
{
    /** The most courses offered: the largest page the API gives. */
    private const int COURSES = 200;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<CourseList> The read asked; null until it is, or where the person may not make it. */
    private ?PendingCall $asked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask for the read the choices are made of, in the request's pool, once, where the person may make it.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        // listCourses is public; the choices are every course, read for a holder of what readCourseNeighbors asks, the permission to read every course.
        if ($this->access->mayCall('readCourseNeighbors')) {
            $this->asked = $this->pool->listCourses(limit: self::COURSES);
        }
    }

    /**
     * The courses, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see courses, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $this->ask();
        $courses = $this->asked?->answer();
        if (! $courses instanceof CourseList) {
            return null;
        }
        $choices = [];
        foreach ($courses->items as $course) {
            $choices[$course->id] = $course->name;
        }

        return $choices;
    }
}
