<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Programs\Program;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\TeachingOffers\TeacherNeeds;
use App\Services\TeachingOffers\TeachingOfferReader;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Sessions\ProgramDetails;
use App\Support\TeachingOffers\TeachingOfferInput;

/**
 * The chapter of offers to teach (docs/design.md EVT-18), made at the real now through the teaching offers
 * part, as an instructor would offer on the portal: the first three of the set's programs that need a
 * teacher, with the session requests made before it, are offered for by the sample instructor, the first
 * sample member who signs in, who is first put on each program's list of instructors, with two evenings two
 * and three weeks ahead. Each offer is left open, for an admin to accept. A person who has three offers
 * open already is given none more, so a second load on the same day adds nothing; where no program needs a
 * teacher, it makes none.
 */
final readonly class TeachingOfferSamples implements SampleChapter
{
    /** The roster number of the sample instructor. */
    private const int INSTRUCTOR = 0;

    /** How many programs the sample instructor offers to teach. */
    private const int OFFERS = 3;

    /**
     * @param  TeachingOffers  $offers  Makes the offer.
     * @param  TeachingOfferReader  $reader  The offers open already.
     * @param  TeacherNeeds  $needs  Which program needs a teacher.
     * @param  Programs  $programs  Each program's record.
     * @param  ProgramInstructors  $programInstructors  The program's list of instructors.
     */
    public function __construct(
        private TeachingOffers $offers,
        private TeachingOfferReader $reader,
        private TeacherNeeds $needs,
        private Programs $programs,
        private ProgramInstructors $programInstructors,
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
     * Offer to teach the first three programs that need a teacher, where the sample instructor has fewer open.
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
        $programs = array_values(array_filter(array_map(fn (ProgramDetails $details): ?Program => $this->programs->record($details->id), array_values($context->programs))));
        $offered = count(array_filter($programs, fn (Program $program): bool => $this->reader->openFor($instructor->id, $program->id, null) !== null));
        $made = 0;
        foreach ($programs as $program) {
            if ($offered >= self::OFFERS || ! $this->needs->programNeedsOne($program)) {
                continue;
            }
            if ($this->programInstructors->add(null, $program, $instructor) !== true) {
                continue;
            }
            $evening = $context->now->setTime(18, 0);
            if ($this->offers->offer($instructor, TeachingOfferInput::forProgram($program, [$evening->modify('+14 days'), $evening->modify('+21 days')], 'Weekday evenings suit me best.')) instanceof TeachingOffer) {
                $offered++;
                $made++;
            }
        }

        return $made;
    }
}
