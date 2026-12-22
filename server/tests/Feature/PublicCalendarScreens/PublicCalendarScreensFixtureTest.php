<?php

declare(strict_types=1);

namespace Tests\Feature\PublicCalendarScreens;

use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use Database\Fixtures\PublicCalendarScreensFixture;
use Tests\Feature\Sessions\SessionsTestCase;

/**
 * The fixture the calendar's browser specs build with (docs/codingStandards.md, Tests): from tomorrow by the
 * clock, a visitor's calendar holds the open nights and the public meetups as things to just come to, the
 * classes for everyone with both prices, a long class, the canceled night marked, and the fair
 * at a place elsewhere that a person just comes to, the sessions for members, and no private booking; the chip for what a person
 * can just come to lists what nobody registers for; a member who signs in sees the classes for members too, at the
 * member's price; and its category with nothing lists nothing.
 */
final class PublicCalendarScreensFixtureTest extends SessionsTestCase
{
    public function test_a_visitors_calendar_holds_every_published_session_those_for_members_among_them_and_nothing_private(): void
    {
        $this->travelTo(CarbonImmutable::now()->addDays(40)->setTime(9, 30));
        $made = $this->app->make(PublicCalendarScreensFixture::class)->calendar();
        $ids = static fn (Session ...$sessions): array => array_map(static fn (Session $session): string => $session->public_id, $sessions);

        $listed = [...$this->listed($this->span($made['category']['id'], 0, 40)), ...$this->listed($this->span($made['otherCategory']['id'], 0, 40))];

        $shown = [...$ids(...$made['openNights']), ...$ids(...$made['meetups']), ...$ids($made['twoPriceClass'], $made['onlineClass'], $made['longClass'], $made['canceledNight'], $made['fairElsewhere'], $made['membersClass'], $made['pricedMembersClass'], $made['membersSocial']), ...$ids(...$made['workDays'])];
        $this->assertEqualsCanonicalizing($shown, array_values(array_unique($listed)));
        $this->assertNotContains($made['privateBooking']->public_id, $listed);
        $justCome = $this->listed($this->span($made['category']['id'], 0, 40).'&registration=none');
        $this->assertEqualsCanonicalizing([...$ids(...$made['openNights']), ...$ids(...$made['meetups']), $made['membersSocial']->public_id, ...$ids(...$made['workDays'])], $justCome);
        $this->callOperation('GET', '/api/v1/sessions/'.$made['twoPriceClass']->public_id)->assertStatus(200)->assertJsonPath('priceFor', 'nonmember')->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 3500)->assertJsonPath('pricingLevels.0.memberPrice.amount', 2000);
        $this->callOperation('GET', '/api/v1/sessions/'.$made['canceledNight']->public_id)->assertStatus(200)->assertJsonPath('cancellation.reason', PublicCalendarScreensFixture::CANCEL_REASON);
        $long = $this->callOperation('GET', '/api/v1/sessions/'.$made['longClass']->public_id)->assertStatus(200);
        $this->assertSame(150 * 60, CarbonImmutable::parse((string) $long->json('endsAt'))->getTimestamp() - CarbonImmutable::parse((string) $long->json('startsAt'))->getTimestamp(), 'The long class lasts two and a half hours.');
        $this->callOperation('GET', '/api/v1/sessions/'.$made['fairElsewhere']->public_id)->assertStatus(200)->assertJsonPath('registration', 'none')->assertJsonPath('place.words', PublicCalendarScreensFixture::ELSEWHERE);
        $first = (string) $this->callOperation('GET', '/api/v1/sessions/'.$made['openNights'][0]->public_id)->assertStatus(200)->json('startsAt');
        $this->assertTrue(CarbonImmutable::parse($first)->isAfter(CarbonImmutable::now()), 'The first night is after the clock the fixture was given.');
    }

    public function test_its_member_signs_in_and_sees_the_classes_for_members_at_the_members_price(): void
    {
        $made = $this->app->make(PublicCalendarScreensFixture::class)->calendar();
        $member = $this->app->make(PublicCalendarScreensFixture::class)->member('a long sample password for the calendar');
        [, $headers] = $this->signedIn(person: $member['person']);

        $listed = $this->listed($this->span($made['category']['id'], 0, 40), $headers);

        $this->assertContains($made['membersClass']->public_id, $listed);
        $this->assertContains($made['pricedMembersClass']->public_id, $listed);
        $this->assertNotContains($made['privateBooking']->public_id, $listed);
        $this->callOperation('GET', '/api/v1/sessions/'.$made['pricedMembersClass']->public_id, headers: $headers)->assertStatus(200)->assertJsonPath('priceFor', 'member')->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000);
    }

    public function test_its_category_with_nothing_lists_nothing(): void
    {
        $this->app->make(PublicCalendarScreensFixture::class)->calendar();
        $empty = $this->app->make(PublicCalendarScreensFixture::class)->categoryWithNothing();

        $this->assertStringStartsWith('Sample category', $empty['name']);
        $this->assertSame([], $this->listed($this->span($empty['id'], 0, 40)));
    }
}
