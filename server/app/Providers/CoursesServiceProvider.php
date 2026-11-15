<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\CourseBook;
use App\Contracts\PathRecordResolver;
use App\Services\Courses\CoursePathResolver;
use App\Services\Courses\Courses;
use App\Support\Api\PathRecords;
use Illuminate\Support\ServiceProvider;

/**
 * The courses part (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): the reusable definitions of classes, with
 * their defaults and their lines for the age bands.
 *
 * It answers the courses to the other parts through {@see CourseBook}, and resolves the path parameter
 * `courseId`, which names its record.
 */
final class CoursesServiceProvider extends ServiceProvider
{
    /**
     * Answer the courses to the other parts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(CourseBook::class, Courses::class);
    }

    /**
     * Declare the path parameter.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('courseId', fn (): PathRecordResolver => $this->app->make(CoursePathResolver::class));
    }
}
