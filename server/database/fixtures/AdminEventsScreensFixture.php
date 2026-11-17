<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Enums\Events\EventRegistration;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of the admins' event screens build on (docs/codingStandards.md, Browser tests;
 * docs/design.md W-39, W-54, EVT-15): an area, a category and a course with two prices, which the spec
 * schedules a class of through the screens, and a published open night that nobody registers for, which
 * the spec repeats weekly through the screens. Each is made through the services an operation calls,
 * with every time taken from the clock, and every name carries a random tail through the fixtures it
 * leans on, so what one spec makes never meets what another made. The caller sets who is acting.
 */
final readonly class AdminEventsScreensFixture
{
    /** How far ahead of now the open night meets, so it is on the coming weeks of the calendar. */
    private const string OPEN_NIGHT_AHEAD = '+2 days';

    /** How long the open night lasts. */
    private const int OPEN_NIGHT_MINUTES = 180;

    /**
     * @param  AreaFixture  $areas  The areas.
     * @param  EventCategoryFixture  $categories  The categories.
     * @param  CourseFixture  $courses  The courses.
     * @param  EventFixture  $events  The events.
     * @param  RandomSource  $random  The tail of the open night's title.
     * @param  ClockInterface  $clock  Now.
     */
    public function __construct(
        private AreaFixture $areas,
        private EventCategoryFixture $categories,
        private CourseFixture $courses,
        private EventFixture $events,
        private RandomSource $random,
        private ClockInterface $clock,
    ) {}

    /**
     * An area, a category and a course with a member's and a nonmember's price, each as its public id and
     * its name, which a spec picks on the event form.
     *
     * @return array{area: array{publicId: string, name: string}, category: array{publicId: string, name: string}, course: array{publicId: string, name: string}}
     */
    public function ground(): array
    {
        $area = $this->areas->area();
        $category = $this->categories->category();
        $course = $this->courses->withTwoPrices();

        return [
            'area' => ['publicId' => $area->id, 'name' => $area->name],
            'category' => ['publicId' => $category->id, 'name' => $category->name],
            'course' => self::named($course),
        ];
    }

    /**
     * A published open night that nobody registers for, for everyone and free, in an area of its own, meeting
     * once, two days from now on the hour; a spec repeats it.
     *
     * @return array{event: Event, title: string, area: string, categoryId: string}
     *
     * @throws \LogicException When the events part refuses it.
     */
    public function openNight(): array
    {
        $area = $this->areas->area();
        $title = 'Open night '.bin2hex($this->random->bytes(4));
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $start = $now->modify(self::OPEN_NIGHT_AHEAD)->setTime((int) $now->format('H'), 0);
        $category = $this->categories->category();
        $event = $this->events->event($title, [$category], EventFixture::area($area), $start, ['registration' => EventRegistration::None], self::OPEN_NIGHT_MINUTES);

        return ['event' => $event, 'title' => $title, 'area' => $area->name, 'categoryId' => $category->id];
    }

    /**
     * A course as its public id and its name.
     *
     * @param  Course  $course  The course.
     * @return array{publicId: string, name: string}
     */
    private static function named(Course $course): array
    {
        return ['publicId' => $course->public_id, 'name' => $course->name];
    }
}
