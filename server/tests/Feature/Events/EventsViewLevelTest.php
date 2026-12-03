<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventRegistration;
use Database\Fixtures\EventFixture;

/**
 * A role at the level view in events reads and never writes (docs/design.md PRM-2, PRM-3): it calls every
 * read of categories, courses, events and the calendar, and is refused every write of them.
 */
final class EventsViewLevelTest extends EventsTestCase
{
    public function test_a_role_at_view_in_events_calls_every_read_and_is_refused_every_write(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseView, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $area = $this->ground->area();
        $category = $this->ground->category();
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $event = $this->events->event('Listed', [$category], EventFixture::area($area), $this->at(2), ['registration' => EventRegistration::None]);
        $span = 'from='.$this->at(0)->format('Y-m-d').'&until='.$this->at(10)->format('Y-m-d');

        foreach ([
            '/api/v1/eventCategories',
            '/api/v1/courses',
            "/api/v1/courses/{$course->id}",
            '/api/v1/events?state=draft,published,private,canceled',
            "/api/v1/events/{$event->public_id}/neighbors",
            '/api/v1/events?'.$span,
            "/api/v1/events/{$event->public_id}",
        ] as $read) {
            $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        }

        $key = fn (): array => [...$as, 'Idempotency-Key' => 'view-'.$this->unknownId()->value];
        foreach ([
            ['POST', '/api/v1/areas', ['name' => 'Area two']],
            ['PATCH', "/api/v1/areas/{$area->id}", ['name' => 'Area three']],
            ['DELETE', "/api/v1/areas/{$area->id}", null],
            ['POST', '/api/v1/eventCategories', ['name' => 'Second category']],
            ['PATCH', "/api/v1/eventCategories/{$category->id}", ['name' => 'Third category']],
            ['DELETE', "/api/v1/eventCategories/{$category->id}", null],
            ['POST', '/api/v1/courses', ['name' => 'Safety class two']],
            ['PATCH', "/api/v1/courses/{$course->id}", ['name' => 'Safety class three']],
            ['DELETE', "/api/v1/courses/{$course->id}", null],
            ['POST', '/api/v1/events', ['title' => 'Refused', 'categoryIds' => [$category->id]]],
            ['PATCH', "/api/v1/events/{$event->public_id}", ['title' => 'Refused']],
            ['PUT', "/api/v1/events/{$event->public_id}/meetings", ['meetings' => [['startsAt' => self::iso($this->at(3)), 'areas' => [['areaId' => $area->id]]]], 'place' => ['type' => 'area'], 'reason' => 'Moved.']],
            ['POST', "/api/v1/events/{$event->public_id}/publish", null],
            ['POST', "/api/v1/events/{$event->public_id}/cancel", ['reason' => 'Gone.']],
            ['POST', "/api/v1/events/{$event->public_id}/repeat", ['recurrence' => ['frequency' => 'weekly', 'count' => 3]]],
        ] as [$method, $path, $body]) {
            $this->callOperation($method, $path, $body, $key())->assertStatus(403);
        }
    }
}
