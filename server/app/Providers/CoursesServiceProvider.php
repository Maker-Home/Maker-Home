<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\CourseInstructorList;
use App\Contracts\PathRecordResolver;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Services\Courses\CourseInstructorCheck;
use App\Services\Courses\CoursePathResolver;
use App\Services\Courses\Courses;
use App\Services\Courses\CoursesSearchSource;
use App\Support\Api\PathRecords;
use App\Support\Search\SearchSources;
use Illuminate\Support\ServiceProvider;

/**
 * The courses part (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): the reusable definitions of classes, with
 * their defaults and their lines for the age bands.
 *
 * It answers the courses to the other parts through {@see CourseBook}, and who may teach each through
 * {@see CourseInstructorList}, and resolves the path parameter
 * `courseId`, which names its record.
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
    }

    /**
     * Declare the path parameter, and offer the courses to search.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('courseId', fn (): PathRecordResolver => $this->app->make(CoursePathResolver::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Courses, fn (): SearchSource => $this->app->make(CoursesSearchSource::class));
    }
}
