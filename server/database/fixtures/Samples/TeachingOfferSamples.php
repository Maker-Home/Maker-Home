<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Courses\Course;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\TeachingOffers\TeacherNeeds;
use App\Services\TeachingOffers\TeachingOfferReader;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\EventGround\CourseFacts;
use App\Support\TeachingOffers\TeachingOfferInput;

/**
 * The chapter of offers to teach (docs/design.md EVT-18), made at the real now through the teaching offers
 * part, as an instructor would offer on the portal: the first three of the set's courses that need a
 * teacher, with the class requests made before it, are offered for by the sample instructor, the first
 * sample member who signs in, who is first put on each course's list of instructors, with two evenings two
 * and three weeks ahead. Each offer is left open, for an admin to accept. A person who has three offers
 * open already is given none more, so a second load on the same day adds nothing; where no course needs a
 * teacher, it makes none.
 */
final readonly class TeachingOfferSamples implements SampleChapter
{
    /** The roster number of the sample instructor. */
    private const int INSTRUCTOR = 0;

    /** How many courses the sample instructor offers to teach. */
    private const int OFFERS = 3;

    /**
     * @param  TeachingOffers  $offers  Makes the offer.
     * @param  TeachingOfferReader  $reader  The offers open already.
     * @param  TeacherNeeds  $needs  Which course needs a teacher.
     * @param  Courses  $courses  Each course's record.
     * @param  CourseInstructors  $courseInstructors  The course's list of instructors.
     */
    public function __construct(
        private TeachingOffers $offers,
        private TeachingOfferReader $reader,
        private TeacherNeeds $needs,
        private Courses $courses,
        private CourseInstructors $courseInstructors,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'teachingOffers';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'offers to teach';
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
     * Offer to teach the first three courses that need a teacher, where the sample instructor has fewer open.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $instructor = $context->people[self::INSTRUCTOR] ?? null;
        if ($instructor === null) {
            return 0;
        }
        $courses = array_values(array_filter(array_map(fn (CourseFacts $facts): ?Course => $this->courses->record($facts->id), array_values($context->courses))));
        $offered = count(array_filter($courses, fn (Course $course): bool => $this->reader->openFor($instructor->id, $course->id, null) !== null));
        $made = 0;
        foreach ($courses as $course) {
            if ($offered >= self::OFFERS || ! $this->needs->courseNeedsOne($course)) {
                continue;
            }
            if ($this->courseInstructors->add(null, $course, $instructor) !== true) {
                continue;
            }
            $evening = $context->now->setTime(18, 0);
            if ($this->offers->offer($instructor, new TeachingOfferInput($course->public_id, null, [$evening->modify('+14 days'), $evening->modify('+21 days')], 'Weekday evenings suit me best.')) instanceof TeachingOffer) {
                $offered++;
                $made++;
            }
        }

        return $made;
    }
}
