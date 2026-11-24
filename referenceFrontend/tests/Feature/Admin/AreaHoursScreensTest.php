<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\AccessRecordWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Hours card on an area's page (docs/design.md ACC-16), with the client faked: its own periods in
 * words, or "Every hour", then the hours of each area above it, the nearest first, each named with a link
 * to its page, and who the hours hold for, with no press of its own (the hours are a group of the area's
 * one Edit, PlaceEditScreensTest); no card on a tool's page. And the words the access record gives the
 * reasons of a plan's areas and hours.
 */
final class AreaHoursScreensTest extends AdminScreenTestCase
{
    public function test_the_card_draws_its_own_hours_then_those_of_each_area_above_with_a_link_to_it(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $id = A::id('wood');
        $building = ['id' => A::id('building'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Building'];
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, self::hours([self::period('monday', '09:00', '17:00')], [['area' => $building, 'hours' => [self::period('friday', '18:00', '24:00')]]])
            + PlaceScreensTest::area('wood', 'Wood shop', 'building'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop', 'building')]));

        $page = $this->get('/admin/areas/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Facts', 'Hours', 'Monday 9:00 am – 5:00 pm', 'Also limited by', 'Building', 'Friday 6:00 pm – midnight',
            'These hours hold for members. A class&#039;s registration and a class pass keep to the class&#039;s times.', 'Areas inside'], false);
        $card = InPlace::part((string) $page->getContent(), 'placeHours');
        $this->assertStringContainsString('<a href="http://localhost/admin/areas/'.A::id('building').'">Building</a>:', $card);
        $this->assertStringNotContainsString('Every hour', $card);
        $this->assertStringNotContainsString('Edit hours', $card, 'The hours are a group of the area\'s Edit, with no press of their own.');
    }

    public function test_an_area_with_no_hours_says_every_hour_and_a_tools_page_has_no_hours_card(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view']);
        $id = A::id('wood');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, self::hours([]) + PlaceScreensTest::area('wood', 'Wood shop'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([]));

        $card = InPlace::part((string) $this->get('/admin/areas/'.$id)->assertOk()->getContent(), 'placeHours');

        $this->assertStringContainsString('data-testid="everyHour">Every hour</p>', $card);
        $this->assertStringNotContainsString('Also limited by', $card);

        $tool = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$tool, 200, PlaceScreensTest::tool('saw', 'Table saw'));
        $this->get('/admin/tools/'.$tool)->assertOk()->assertDontSee('id="placeHours"', false)->assertDontSee('Edit hours');
    }

    public function test_a_deleted_area_shows_its_card(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $id = A::id('wood');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + self::hours([]) + PlaceScreensTest::area('wood', 'Wood shop'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));

        $this->get('/admin/areas/'.$id)->assertOk()->assertSee('Every hour');
    }

    public function test_the_access_record_gives_a_plans_reasons_their_words(): void
    {
        $this->assertSame('Not on the plan', AccessRecordWords::reason('planNotValidHere'));
        $this->assertSame('Outside hours', AccessRecordWords::reason('outsideHours'));
    }

    /**
     * An area's hours as its read answers them.
     *
     * @param  list<array<string, string>>  $own  Its own periods.
     * @param  list<array<string, mixed>>  $above  Each area above with hours, the nearest first.
     * @return array<string, mixed>
     */
    private static function hours(array $own, array $above = []): array
    {
        return ['hardware' => [], 'hours' => $own, 'hoursAbove' => $above];
    }

    /**
     * A period as the API answers it.
     *
     * @param  string  $day  Its day.
     * @param  string  $opens  When it opens.
     * @param  string  $closes  When it closes.
     * @return array{dayOfWeek: string, opens: string, closes: string}
     */
    private static function period(string $day, string $opens, string $closes): array
    {
        return ['dayOfWeek' => $day, 'opens' => $opens, 'closes' => $closes];
    }
}
