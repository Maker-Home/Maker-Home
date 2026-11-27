<?php

declare(strict_types=1);

namespace Tests\Feature\MemberRegisterScreens;

use Database\Fixtures\PricingLevelScreensFixture;
use Psr\Clock\ClockInterface;
use Tests\Feature\Events\EventsTestCase;

/**
 * The fixture the browser spec of pricing levels builds with (docs/codingStandards.md, Tests): its member
 * reads, with their own personal token, a class of one level at the member's price, after now, of the
 * course made, and the Store without the item it does not show; its admin, who manages items, is given
 * that item by the list, and reads the course.
 */
final class PricingLevelScreensFixtureTest extends EventsTestCase
{
    /** A password long enough for any account. */
    private const string PASSWORD = 'aPricingLevelScreensPassword';

    public function test_its_member_reads_the_class_with_their_token_and_the_store_leaves_the_item_out(): void
    {
        $fixture = $this->app->make(PricingLevelScreensFixture::class);

        $made = $fixture->classWithItem('Fixturelathe');
        $member = $fixture->member(self::PASSWORD);

        $asMember = ['Authorization' => 'Bearer '.$member['token']];
        $event = $this->callOperation('GET', '/api/v1/events/'.$made['event']->public_id, headers: $asMember)->assertOk();
        $this->assertSame('Fixturelathe course', $event->json('title'));
        $this->assertSame($made['course']->public_id, $event->json('course.id'));
        $this->assertSame(['member', 2000], [$event->json('priceFor'), $event->json('pricingLevels.0.memberPrice.amount')]);
        $this->assertCount(1, (array) $event->json('pricingLevels'));
        $this->assertGreaterThan($this->app->make(ClockInterface::class)->now(), new \DateTimeImmutable((string) $event->json('meetings.0.startsAt')));
        $this->assertTrue($event->json('yours.mayRegister'));
        $store = $this->callOperation('GET', '/api/v1/items?limit=200', headers: $asMember)->assertOk();
        $this->assertNotContains($made['item']->public_id, array_column((array) $store->json('items'), 'id'));
    }

    public function test_its_admin_is_given_the_item_the_store_does_not_show_and_reads_the_course(): void
    {
        $fixture = $this->app->make(PricingLevelScreensFixture::class);
        $made = $fixture->classWithItem('Fixturekiln');
        $admin = $fixture->admin(self::PASSWORD);
        $asAdmin = $this->callers->admin($admin['person'])['headers'];

        $items = $this->callOperation('GET', '/api/v1/items?limit=200', headers: $asAdmin)->assertOk();
        $course = $this->callOperation('GET', '/api/v1/courses/'.$made['course']->public_id, headers: $asAdmin)->assertOk();

        $listed = array_values(array_filter((array) $items->json('items'), static fn (mixed $item): bool => is_array($item) && $item['id'] === $made['item']->public_id));
        $this->assertSame(['Fixturekiln kit', false], [$listed[0]['name'] ?? null, $listed[0]['shownInStore'] ?? null]);
        $this->assertSame('Fixturekiln course', $course->json('name'));
        $this->assertCount(10, $admin['recoveryCodes']);
    }
}
