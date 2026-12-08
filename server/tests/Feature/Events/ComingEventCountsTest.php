<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use Database\Fixtures\EventFixture;

/**
 * How many coming events name each category, as the list of categories gives it (docs/design.md EVT-29,
 * EVT-2): the events every caller sees whole on the calendar, published, not private, not canceled, for
 * everyone, with a meeting not yet over, a class counted under its course's categories, each event once
 * however it names a category. A draft, a private event, a canceled one, one for members and one that is
 * over are not counted, and every caller is answered the same.
 */
final class ComingEventCountsTest extends EventsTestCase
{
    public function test_the_list_of_categories_counts_the_coming_events_every_caller_sees_whole(): void
    {
        $counted = $this->ground->category('Counted');
        $other = $this->ground->category('Other');
        $empty = $this->ground->category('Empty');
        $area = $this->ground->area();
        $this->events->event('Open night', [$counted, $other], EventFixture::area($area), $this->at(2), ['registration' => EventRegistration::None]);
        $this->events->event('Later open night', [$counted], self::elsewhere(), $this->at(9), ['registration' => EventRegistration::None], meetings: 3);
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $this->events->event('A class', [$counted], EventFixture::area($area), $this->at(4), ['courseId' => $course->id]);
        $this->events->event('A draft', [$counted], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None], publish: false);
        $this->events->event('For members', [$counted], self::elsewhere(), $this->at(3), ['audience' => EventAudience::Members, 'registration' => EventRegistration::None]);
        $this->events->event('Over by then', [$counted], self::elsewhere(), $this->at(1, 10), ['registration' => EventRegistration::None]);
        $canceled = $this->events->event('Canceled', [$counted], self::elsewhere(), $this->at(5), ['registration' => EventRegistration::None]);
        [, $admin] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$canceled->public_id.'/cancel', ['reason' => 'Snow.'], $admin)->assertStatus(200);
        $this->travelTo($this->at(1, 14));

        $visitor = $this->counts();

        $this->assertSame([3, 1, 0], [$visitor[$counted->id] ?? null, $visitor[$other->id] ?? null, $visitor[$empty->id] ?? null], 'The open nights and the class, each once; not the draft, the one for members, the one over or the one canceled.');
        $this->assertSame($visitor, $this->counts($admin), 'Every caller is answered the same.');
    }

    /**
     * Each category's count by its id, as the list answers it.
     *
     * @param  array<string, string>  $headers  Who asks; nobody when empty.
     * @return array<string, int>
     */
    private function counts(array $headers = []): array
    {
        $counts = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/eventCategories?limit=200', headers: $headers)->assertStatus(200)->json('items') as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && is_int($item['comingEventCount'] ?? null)) {
                $counts[$item['id']] = $item['comingEventCount'];
            }
        }

        return $counts;
    }
}
