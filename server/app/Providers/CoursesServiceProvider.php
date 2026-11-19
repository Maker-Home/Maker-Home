<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Certifications\NewlyCertified;
use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\CourseInstructorList;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Services\Courses\CourseActiveInstructorReferenceHolder;
use App\Services\Courses\CourseActiveInstructors;
use App\Services\Courses\CourseActiveInstructorsTable;
use App\Services\Courses\CourseInstructorCheck;
use App\Services\Courses\CoursePathResolver;
use App\Services\Courses\Courses;
use App\Services\Courses\CoursesSearchSource;
use App\Support\Api\PathRecords;
use App\Support\People\PersonReferenceHolders;
use App\Support\Search\SearchSources;
use Illuminate\Support\ServiceProvider;

/**
 * The courses part (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): the reusable definitions of classes, with
 * their defaults and their lines for the age bands.
 *
 * It answers the courses to the other parts through {@see CourseBook}, and who may teach each through
 * {@see CourseInstructorList}, makes a person newly certified to teach a course active for it
 * ({@see NewlyCertified}), and resolves the path parameter `courseId`, which names its record. A merge of
 * two people moves who is active for each course.
 */
final class CoursesServiceProvider extends ServiceProvider
{
    /**
     * Answer the courses, and who may teach each, to the other parts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(CourseBook::class, Courses::class);
        $this->app->singleton(CourseInstructorList::class, CourseInstructorCheck::class);
        $this->app->singleton(CourseActiveInstructorsTable::class);
        $this->app->singleton(NewlyCertified::class, CourseActiveInstructors::class);
    }

    /**
     * Declare the path parameter, offer the courses to search, and hold who is active for each course
     * as references to people.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('courseId', fn (): PathRecordResolver => $this->app->make(CoursePathResolver::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Courses, fn (): SearchSource => $this->app->make(CoursesSearchSource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(CourseActiveInstructorReferenceHolder::class));
    }
}
