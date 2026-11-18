<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\TeachingOffers\TeacherNeeds;
use App\Services\TeachingOffers\TeachingOfferReader;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\TeachingOffers\TeachingOfferInput;

/**
 * The chapter of offers to teach (docs/design.md EVT-18), made at the real now through the teaching offers
 * part, as an instructor would offer on the portal: the first of the set's courses that needs a teacher,
 * with the class requests made before it, is offered for by the sample instructor, the first sample member
 * who signs in, who is first put on the course's list of instructors, with two evenings two and three
 * weeks ahead. The offer is left open, for an admin to accept. A person who has an open offer already is
 * given none more, so a second load on the same day adds nothing; where no course needs a teacher, it
 * makes none.
 */
final readonly class TeachingOfferSamples implements SampleChapter
{
    /** The roster number of the sample instructor. */
    private const int INSTRUCTOR = 0;

    /**
     * @param  TeachingOffers  $offers  Makes the offer.
     * @param  TeachingOfferReader  $reader  The offers there already.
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
     * Offer to teach the first course that needs a teacher, where the sample instructor has no open offer.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $instructor = $context->people[self::INSTRUCTOR] ?? null;
        if ($instructor === null || $this->reader->hasOpen($instructor->id)) {
            return 0;
        }
        foreach (array_values($context->courses) as $facts) {
            $course = $this->courses->record($facts->id);
            if ($course === null || ! $this->needs->courseNeedsOne($course)) {
                continue;
            }
            if ($this->courseInstructors->add(null, $course, $instructor) !== true) {
                return 0;
            }
            $evening = $context->now->setTime(18, 0);
            $offered = $this->offers->offer($instructor, new TeachingOfferInput($facts->id, null, [$evening->modify('+14 days'), $evening->modify('+21 days')], 'Weekday evenings suit me best.'));

            return $offered instanceof TeachingOffer ? 1 : 0;
        }

        return 0;
    }
}
