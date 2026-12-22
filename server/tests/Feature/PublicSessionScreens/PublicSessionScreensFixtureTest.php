<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessionScreens;

use App\Enums\Memberships\MembershipStatus;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipStatusService;
use Carbon\CarbonImmutable;
use Database\Fixtures\PublicSessionScreensFixture;
use Psr\Clock\ClockInterface;
use Tests\ApiTestCase;
use Tests\Feature\Sessions\SessionsTestCase;

/**
 * The fixture the browser specs of one session's own page build with (docs/codingStandards.md, Tests):
 * with the clock moved, each of its sessions is after that moment, and readSession answers each as the page
 * needs it, to a visitor and to its member; its member is in good standing and its nonmember holds no
 * membership; and a second call makes a set of its own beside the first, with nothing refused.
 */
final class PublicSessionScreensFixtureTest extends SessionsTestCase
{
    /** A password long enough for any account. */
    private const string PASSWORD = 'aPublicSessionScreensPassword';

    public function test_with_the_clock_moved_each_event_is_answered_as_the_event_page_needs_it(): void
    {
        $this->travelTo(CarbonImmutable::now()->addDays(40));
        $now = $this->app->make(ClockInterface::class)->now();
        $fixture = $this->app->make(PublicSessionScreensFixture::class);

        $made = $fixture->events();

        [, $admin] = $this->admin();
        foreach ($made as $session) {
            $starts = (string) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $admin)->assertStatus(200)->json('startsAt');
            $this->assertGreaterThan($now, new \DateTimeImmutable($starts), 'Every event is after the moved clock.');
        }
        $read = fn (Session $session, array $headers = []): array => (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $headers)->assertStatus(200)->json();
        $priced = $read($made['twoPriceClass']);
        $this->assertSame(['here', 2000, 3500, 1500], [$priced['registration'], $priced['pricingLevels'][0]['memberPrice']['amount'], $priced['pricingLevels'][0]['nonmemberPrice']['amount'], $priced['pricingLevels'][0]['materialsFee']['amount']]);
        $this->assertSame(['limit' => 8, 'left' => 8, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null], ApiTestCase::withoutTags($priced['seats']));
        $this->assertSame([0, 4000], [$read($made['freeForMembers'])['pricingLevels'][0]['memberPrice']['amount'], $read($made['freeForMembers'])['pricingLevels'][0]['nonmemberPrice']['amount']]);
        $this->assertSame('none', $read($made['openNight'])['registration']);
        $elsewhere = $read($made['elsewhere']);
        $this->assertSame(['none', 'elsewhere', 'The parking lot'], [$elsewhere['registration'], $elsewhere['place']['type'], $elsewhere['place']['words']]);
        $long = $read($made['longClass']);
        $this->assertSame(150 * 60, (new \DateTimeImmutable($long['endsAt']))->getTimestamp() - (new \DateTimeImmutable($long['startsAt']))->getTimestamp(), 'The long class lasts two and a half hours.');
        $this->assertSame('The instructor is unwell.', $read($made['canceled'])['cancellation']['reason']);
        foreach (['draft', 'privateBooking'] as $hidden) {
            $this->callOperation('GET', '/api/v1/sessions/'.$made[$hidden]->public_id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertSame('area', $read($made['forMembers'])['place']['type'], 'A visitor reads the event for members whole.');

        $member = $fixture->member(self::PASSWORD);
        [, $asMember] = $this->signedIn(person: $member['person']);
        $this->assertSame('member', $read($made['forMembers'], $asMember)['priceFor']);
        $nonmember = $fixture->nonmember(self::PASSWORD);
        [, $asNonmember] = $this->signedIn(person: $nonmember['person']);
        $this->assertSame('audienceExcludes', $read($made['forMembers'], $asNonmember)['yours']['missing']['code']);
        $this->assertSame('nonmember', $read($made['twoPriceClass'], $asNonmember)['priceFor']);
    }

    public function test_its_member_is_in_good_standing_and_a_second_call_makes_a_set_of_its_own(): void
    {
        $fixture = $this->app->make(PublicSessionScreensFixture::class);
        $member = $fixture->member(self::PASSWORD);
        $statuses = $this->app->make(MembershipStatusService::class)->getMembershipStatusesAt([$member['membership']], $this->app->make(ClockInterface::class)->now());
        $this->assertSame(MembershipStatus::Good, $statuses[$member['membership']->id]);

        $first = $fixture->events();
        $second = $fixture->events();

        $this->assertSame([], array_intersect(array_map(static fn (Session $session): string => $session->public_id, $first), array_map(static fn (Session $session): string => $session->public_id, $second)));
    }
}
