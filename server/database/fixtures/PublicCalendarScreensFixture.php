<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Events\CourseRepository;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Events\EventRepository;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventPlaceInput;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of the calendar build on (docs/codingStandards.md, Browser tests; docs/design.md
 * EVT-2, EVT-28, POR-8): a calendar shaped like today's mix, from tomorrow on by the clock given, each
 * event made through the events part's services as an operation would make it, under placeholder words.
 *
 * Today's mix ({@see EventFixture::todaysMix()}): an open night every week that nobody registers for, a
 * class for members with four seats, a class with two prices and a materials fee, a free public meetup
 * every other week, a members' social, two work days, an online class and a private booking. With it: a
 * second class for members with six seats and a price, a class of four meetings a week apart, a night
 * that was canceled, and a fair at a place elsewhere that a person just comes to. Areas, categories and courses are
 * new for each call, with a random tail on every name, so what one spec makes never meets another's, and
 * nothing clashes with what another made. A category no event names gives a calendar that matches
 * nothing. The caller sets who is acting.
 */
final readonly class PublicCalendarScreensFixture
{
    /** The reason the canceled night gives. */
    public const string CANCEL_REASON = 'The room is closed that night.';

    /** The words of the place elsewhere. */
    public const string ELSEWHERE = 'At a hall across town';

    /**
     * @param  AreaFixture  $areas  The areas.
     * @param  EventCategoryFixture  $categories  The categories.
     * @param  CourseFixture  $courses  The courses.
     * @param  CourseRepository  $courseRepository  A course's facts, as the events part reads them.
     * @param  EventFixture  $events  The events.
     * @param  EventRepository  $repository  Cancels the canceled night.
     * @param  PortalGroundScreensFixture  $portal  A member who signs in.
     * @param  ClockInterface  $clock  Today.
     */
    public function __construct(
        private AreaFixture $areas,
        private EventCategoryFixture $categories,
        private CourseFixture $courses,
        private CourseRepository $courseRepository,
        private EventFixture $events,
        private EventRepository $repository,
        private PortalGroundScreensFixture $portal,
        private ClockInterface $clock,
    ) {}

    /**
     * The calendar, from tomorrow on: the two categories, each by its id and its name, and every event
     * made, by what it is.
     *
     * @return array{category: array{id: string, name: string}, otherCategory: array{id: string, name: string}, openNights: list<Event>, membersClass: Event, twoPriceClass: Event, meetups: list<Event>, membersSocial: Event, workDays: list<Event>, onlineClass: Event, privateBooking: Event, pricedMembersClass: Event, fourMeetings: Event, canceledNight: Event, fairElsewhere: Event}
     *
     * @throws \LogicException When the part refuses one.
     */
    public function calendar(): array
    {
        $from = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $area = $this->areas->area('Area one');
        $classroom = $this->areas->area('Area two');
        $category = $this->categories->category('Sample category');
        $other = $this->categories->category('Another category');
        $twoPrices = $this->getDetails($this->courses->withTwoPrices());
        $mix = $this->events->todaysMix($area, $classroom, $category, $this->getDetails($this->courses->forMembers(4)), $twoPrices, $from);
        $canceled = $this->events->event('Canceled night', [$other], EventFixture::area($area), $from->modify('+9 days 18 hours'), ['registration' => EventRegistration::None]);
        $canceled = $this->repository->cancel($canceled, self::CANCEL_REASON);
        if ($canceled instanceof Refusal) {
            throw new \LogicException("The canceled night was refused: {$canceled->devMessage}");
        }

        return [
            'category' => ['id' => $category->id, 'name' => $category->name],
            'otherCategory' => ['id' => $other->id, 'name' => $other->name],
            ...$mix,
            'pricedMembersClass' => $this->events->event('Safety class two', [$category], EventFixture::area($classroom), $from->modify('+10 days 18 hours'), ['courseId' => $this->getDetails($this->courses->forMembers(6, 1000))->id, 'audience' => EventAudience::Members]),
            'fourMeetings' => $this->events->event('Class of four meetings', [$category, $other], EventFixture::area($classroom), $from->modify('+8 days 18 hours'), ['courseId' => $twoPrices->id], 150, 4),
            'canceledNight' => $canceled,
            'fairElsewhere' => $this->events->event('Fair elsewhere', [$other], new EventPlaceInput(EventPlaceType::Elsewhere, words: self::ELSEWHERE), $from->modify('+11 days 10 hours'), ['registration' => EventRegistration::None]),
        ];
    }

    /**
     * A category that no event names, so the calendar filtered by it matches nothing.
     *
     * @return array{id: string, name: string}
     */
    public function categoryWithNothing(): array
    {
        $category = $this->categories->category('Sample category');

        return ['id' => $category->id, 'name' => $category->name];
    }

    /**
     * A member who signs in with a password and holds a membership in good standing today, who sees the
     * events for members.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, membership: Membership}
     */
    public function member(string $password): array
    {
        return $this->portal->member($password);
    }

    /**
     * A course's facts, as the events part reads them.
     *
     * @param  Course  $course  The course.
     *
     * @throws \LogicException When the course is not on record.
     */
    private function getDetails(Course $course): CourseDetails
    {
        return $this->courseRepository->find($course->public_id) ?? throw new \LogicException('The sample course is not on record.');
    }
}
