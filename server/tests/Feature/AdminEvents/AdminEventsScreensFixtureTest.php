<?php

declare(strict_types=1);

namespace Tests\Feature\AdminEvents;

use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\CourseRepository;
use App\Contracts\Events\EventCategoryRepository;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use Carbon\CarbonImmutable;
use Database\Fixtures\AdminEventsScreensFixture;
use Tests\Feature\Events\EventsTestCase;

/**
 * The fixture the browser specs of the admins' event screens build with (docs/codingStandards.md,
 * Tests): its area, category and course are in use under the names it answers, the course with both
 * prices; its open night is published, nobody registers for it, it meets two days from the clock on the
 * hour in an area of its own, and a visitor finds it on the public calendar.
 */
final class AdminEventsScreensFixtureTest extends EventsTestCase
{
    public function test_its_area_category_and_course_are_in_use_under_the_names_it_answers(): void
    {
        $ground = $this->app->make(AdminEventsScreensFixture::class)->ground();

        $area = $this->app->make(AreaRepository::class)->find($ground['area']['publicId']);
        $category = $this->app->make(EventCategoryRepository::class)->find($ground['category']['publicId']);
        $course = $this->app->make(CourseRepository::class)->find($ground['course']['publicId']);
        $this->assertSame([$ground['area']['name'], false], [$area?->name, $area?->retired]);
        $this->assertSame([$ground['category']['name'], false], [$category?->name, $category?->retired]);
        $this->assertNotNull($course);
        $this->assertSame([$ground['course']['name'], false], [$course->name, $course->retired]);
        $this->assertNotNull($course->pricingLevels[0]->memberPrice);
        $this->assertNotNull($course->pricingLevels[0]->nonmemberPrice);
    }

    public function test_its_open_night_is_published_free_two_days_from_the_clock_and_on_the_public_calendar(): void
    {
        $this->travelTo(CarbonImmutable::now()->utc()->startOfDay()->addDays(9)->setTime(14, 25));

        $made = $this->app->make(AdminEventsScreensFixture::class)->openNight();

        $event = $this->fresh($made['event']);
        $this->assertSame(EventState::Published, $event->state());
        $this->assertSame(EventRegistration::None, $event->registration);
        $this->assertStringStartsWith('Open night ', $made['title']);
        $meeting = $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->json('meetings.0');
        $this->assertSame(self::iso(CarbonImmutable::now()->utc()->addDays(2)->setTime(14, 0)), $meeting['startsAt']);
        $this->assertSame(self::iso(CarbonImmutable::now()->utc()->addDays(2)->setTime(17, 0)), $meeting['endsAt']);
        $this->assertContains($event->public_id, $this->listed($this->span($made['categoryId'], 0, 7)));
    }
}
