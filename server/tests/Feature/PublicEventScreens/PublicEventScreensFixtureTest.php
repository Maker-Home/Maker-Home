<?php

declare(strict_types=1);

namespace Tests\Feature\PublicEventScreens;

use App\Enums\Memberships\MembershipStatus;
use App\Models\Events\Event;
use App\Services\Memberships\MembershipStatusService;
use Carbon\CarbonImmutable;
use Database\Fixtures\PublicEventScreensFixture;
use Psr\Clock\ClockInterface;
use Tests\ApiTestCase;
use Tests\Feature\Events\EventsTestCase;

/**
 * The fixture the browser specs of one event's own page build with (docs/codingStandards.md, Tests):
 * with the clock moved, each of its events is after that moment, and readEvent answers each as the page
 * needs it, to a visitor and to its member; its member is in good standing and its nonmember holds no
 * membership; and a second call makes a set of its own beside the first, with nothing refused.
 */
final class PublicEventScreensFixtureTest extends EventsTestCase
{
    /** A password long enough for any account. */
    private const string PASSWORD = 'aPublicEventScreensPassword';

    public function test_with_the_clock_moved_each_event_is_answered_as_the_event_page_needs_it(): void
    {
        $this->travelTo(CarbonImmutable::now()->addDays(40));
        $now = $this->app->make(ClockInterface::class)->now();
        $fixture = $this->app->make(PublicEventScreensFixture::class);

        $made = $fixture->events();

        [, $admin] = $this->admin();
        foreach ($made as $event) {
            $starts = (string) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $admin)->assertStatus(200)->json('meetings.0.startsAt');
            $this->assertGreaterThan($now, new \DateTimeImmutable($starts), 'Every event is after the moved clock.');
        }
        $read = fn (Event $event, array $headers = []): array => (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $headers)->assertStatus(200)->json();
        $priced = $read($made['twoPriceClass']);
        $this->assertSame(['here', 2000, 3500, 1500], [$priced['registration'], $priced['pricingLevels'][0]['memberPrice']['amount'], $priced['pricingLevels'][0]['nonmemberPrice']['amount'], $priced['pricingLevels'][0]['materialsFee']['amount']]);
        $this->assertSame(['limit' => 8, 'left' => 8, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null], ApiTestCase::withoutTags($priced['seats']));
        $this->assertSame([0, 4000], [$read($made['freeForMembers'])['pricingLevels'][0]['memberPrice']['amount'], $read($made['freeForMembers'])['pricingLevels'][0]['nonmemberPrice']['amount']]);
        $this->assertSame('none', $read($made['openNight'])['registration']);
        $elsewhere = $read($made['elsewhere']);
        $this->assertSame(['none', 'elsewhere', 'The parking lot'], [$elsewhere['registration'], $elsewhere['place']['type'], $elsewhere['place']['words']]);
        $series = $read($made['series']);
        $this->assertCount(4, $series['meetings']);
        $this->assertSame(1, count(array_unique(array_map(static fn (array $meeting): string => (new \DateTimeImmutable($meeting['startsAt']))->format('l'), $series['meetings']))), 'The meetings are a week apart.');
        $this->assertSame('The instructor is unwell.', $read($made['canceled'])['cancellation']['reason']);
        foreach (['draft', 'privateBooking'] as $hidden) {
            $this->callOperation('GET', '/api/v1/events/'.$made[$hidden]->public_id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertFalse($read($made['forMembers'])['whole'], 'A visitor reads the event for members in the short form.');

        $member = $fixture->member(self::PASSWORD);
        [, $asMember] = $this->signedIn(person: $member['person']);
        $this->assertSame('member', $read($made['forMembers'], $asMember)['priceFor']);
        $nonmember = $fixture->nonmember(self::PASSWORD);
        [, $asNonmember] = $this->signedIn(person: $nonmember['person']);
        $this->assertSame('This is for members.', $read($made['forMembers'], $asNonmember)['forWhom']);
        $this->assertSame('nonmember', $read($made['twoPriceClass'], $asNonmember)['priceFor']);
    }

    public function test_its_member_is_in_good_standing_and_a_second_call_makes_a_set_of_its_own(): void
    {
        $fixture = $this->app->make(PublicEventScreensFixture::class);
        $member = $fixture->member(self::PASSWORD);
        $statuses = $this->app->make(MembershipStatusService::class)->getMembershipStatusesAt([$member['membership']], $this->app->make(ClockInterface::class)->now());
        $this->assertSame(MembershipStatus::Good, $statuses[$member['membership']->id]);

        $first = $fixture->events();
        $second = $fixture->events();

        $this->assertSame([], array_intersect(array_map(static fn (Event $event): string => $event->public_id, $first), array_map(static fn (Event $event): string => $event->public_id, $second)));
    }
}
