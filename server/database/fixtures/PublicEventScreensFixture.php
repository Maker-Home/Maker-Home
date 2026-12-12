<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Courses\Courses;
use App\Services\Events\EventRepository;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventPlaceInput;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of one event's own page build on (docs/codingStandards.md, Browser tests;
 * docs/design.md EVT-2, EVT-12, EVT-28): one event of each state the page draws, each made through the
 * events part's services as an operation would make it, from the clock, under placeholder names; and a
 * member in good standing and a person with no membership, each signing in with a password.
 *
 * Every call makes areas, a category and courses of its own, each name with a random tail through the
 * fixtures it leans on, so what one spec makes never meets what another made and no two events clash in
 * an area. The caller sets who is acting, as with {@see EventFixture}.
 */
final readonly class PublicEventScreensFixture
{
    /**
     * @param  AreaFixture  $areas  The areas.
     * @param  EventCategoryFixture  $categories  The categories.
     * @param  CourseFixture  $courses  The courses' shapes.
     * @param  Courses  $coursesPart  Answers a course's facts.
     * @param  EventFixture  $events  The events.
     * @param  EventRepository  $repository  Cancels one.
     * @param  SignInPagesFixture  $signIns  People who sign in with a password.
     * @param  MembershipFixture  $memberships  A membership in good standing.
     * @param  ClockInterface  $clock  Now, from which every event is placed.
     */
    public function __construct(
        private AreaFixture $areas,
        private EventCategoryFixture $categories,
        private CourseFixture $courses,
        private Courses $coursesPart,
        private EventFixture $events,
        private EventRepository $repository,
        private SignInPagesFixture $signIns,
        private MembershipFixture $memberships,
        private ClockInterface $clock,
    ) {}

    /**
     * One event of each state the event's page draws, from tomorrow on: a class for everyone with two
     * prices and a materials fee; a class for everyone that is free for members; an open night nobody
     * registers for; an event at a place elsewhere that a person just comes to; a class of four weekly
     * meetings; a class for members; a class that was canceled, with its reason; a draft; and a private
     * booking of an area.
     *
     * @return array{twoPriceClass: Event, freeForMembers: Event, openNight: Event, elsewhere: Event, series: Event, forMembers: Event, canceled: Event, draft: Event, privateBooking: Event}
     *
     * @throws \LogicException When the part refuses an event or the canceling.
     */
    public function events(): array
    {
        $area = $this->areas->area('Area one');
        $classroom = $this->areas->area('Area two');
        $category = $this->categories->category('Sample category');
        $twoPrices = $this->getDetails($this->courses->withTwoPrices(2000, 3500, 1500, 8));
        $freeForMembers = $this->getDetails($this->courses->withTwoPrices(0, 4000, 0, 8));
        $membersCourse = $this->getDetails($this->courses->forMembers(6, 0));
        $day = fn (int $days, int $hour): \DateTimeImmutable => \DateTimeImmutable::createFromInterface($this->clock->now())
            ->setTimezone(new \DateTimeZone('UTC'))->setTime($hour, 0)->modify("+{$days} days");
        $canceled = $this->events->event('Canceled class', [$category], EventFixture::area($area), $day(6, 18), ['courseId' => $twoPrices->id]);
        $canceled = $this->repository->cancel($canceled, 'The instructor is unwell.');
        if ($canceled instanceof Refusal) {
            throw new \LogicException("The sample canceling was refused: {$canceled->devMessage}");
        }

        return [
            'twoPriceClass' => $this->events->twoPriceClass($area, $category, $twoPrices, $day(1, 18)),
            'freeForMembers' => $this->events->event('Sample class', [$category], EventFixture::area($area), $day(2, 14), ['courseId' => $freeForMembers->id]),
            'openNight' => $this->events->openNights($area, $category, $day(3, 22), 1)[0],
            'elsewhere' => $this->events->event('Outside fair', [$category], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The parking lot'), $day(4, 15), ['registration' => EventRegistration::None, 'description' => 'A fair nearby, out in the parking lot. Just come.']),
            'series' => $this->events->event('Four evenings', [$category], EventFixture::area($classroom), $day(1, 22), ['courseId' => $twoPrices->id], 150, 4),
            'forMembers' => $this->events->membersClass($classroom, $category, $membersCourse, $day(2, 18)),
            'canceled' => $canceled,
            'draft' => $this->events->event('Draft class', [$category], EventFixture::area($area), $day(5, 18), ['courseId' => $twoPrices->id], publish: false),
            'privateBooking' => $this->events->privateBooking($classroom, $category, $day(5, 12)),
        ];
    }

    /**
     * A member who signs in with a password and holds a membership in good standing today.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, membership: Membership}
     */
    public function member(string $password): array
    {
        $made = $this->signIns->withPassword($password);

        return [...$made, 'membership' => $this->memberships->inGoodStanding(null, $made['person'])];
    }

    /**
     * A person who signs in with a password and holds no membership: a nonmember, outside the audience
     * of an event for members.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string}
     */
    public function nonmember(string $password): array
    {
        return $this->signIns->withPassword($password);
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
        return $this->coursesPart->find($course->public_id) ?? throw new \LogicException('The sample course is not on record.');
    }
}
