<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Models\Courses\Course;
use App\Services\Courses\Courses;
use App\Services\Imports\ImportedCourseReviews;
use App\Support\Courses\CourseChange;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Container\Container;

/**
 * Has the classes of each course an import made ask their attendees for a review (docs/design.md EVT-47,
 * MIG-6): a course asks from the day it is made, and one the import made before that does not, until this
 * is run. It is run by a person, once, after the import.
 *
 * Which courses: each in use that a live link of type `course` from any source leads to
 * ({@see ImportedCourseReviews}). One that asks already, or follows the organization's setting, is listed as
 * unchanged. Each other is turned on
 * through the ordinary change of a course, which records and announces it as any change does. Nothing is
 * read from a source.
 *
 * It prints one line a course left unchanged, by name and id, a table of those it turns on, and ends with
 * the counts.
 *
 *     mh oneoff ask-reviews-of-imported-courses
 *         What would be turned on
 *     mh oneoff ask-reviews-of-imported-courses --dry-run=no --for=<person id>
 *         Turn them on
 */
#[Signature('mh:oneoff:ask-reviews-of-imported-courses')]
#[Description('Have the classes of each course an import made ask their attendees for a review')]
final class AskReviewsOfImportedCoursesCommand extends OneOffCommand
{
    /**
     * Artisan makes every command when it starts, before a run is asked for, and the courses part's
     * services need the master key, so they are made when the script runs, as
     * {@see RefreshImportedCourseDescriptionsCommand} makes its own.
     *
     * @param  Container  $container  Makes the services the run uses.
     */
    public function __construct(private readonly Container $container)
    {
        parent::__construct();
    }

    /**
     * Find the courses an import made that do not ask for reviews and, when told to, turn it on.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $unchanged = 0;
        $writes = [];
        foreach ($this->container->make(ImportedCourseReviews::class)->of() as $course) {
            if ($course->class_reviews_asked !== false) {
                $unchanged++;
                $this->line("{$course->name} ({$course->public_id}): unchanged, it asks for reviews already.");
            } else {
                $writes[] = $course;
            }
        }

        $rows = array_map(static fn (Course $course): array => [$course->name, $course->public_id], $writes);
        if (! $this->confirmChanges($run, ['Course', 'Id'], $rows)) {
            $this->countLine(count($writes), $unchanged, true);

            return self::SUCCESS;
        }

        $courses = $this->container->make(Courses::class);
        $written = 0;
        foreach ($writes as $course) {
            $changed = $courses->change($course, new CourseChange(null, null, null, false, null, false, null, null, classReviewsAsked: true, classReviewsAskedSent: true));
            if ($changed instanceof Refusal) {
                $this->error("Stopped at {$course->name} ({$course->public_id}): ".$changed->message);
                $this->countLine($written, $unchanged, false);
                $this->error('Nothing more was written.');

                return self::FAILURE;
            }
            $written++;
        }
        $this->countLine($written, $unchanged, false);

        return self::SUCCESS;
    }

    /**
     * Print the counts of the run.
     *
     * @param  int  $turnedOn  How many courses are, or would be, turned on.
     * @param  int  $unchanged  How many ask already.
     * @param  bool  $wouldBe  Whether nothing was written, so the first count is of what would be.
     */
    private function countLine(int $turnedOn, int $unchanged, bool $wouldBe): void
    {
        $this->info(($wouldBe ? 'To turn on ' : 'Turned on ').$turnedOn.", unchanged {$unchanged}.");
    }
}
