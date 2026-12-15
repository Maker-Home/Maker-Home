<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\AccessRecordWords;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The group Hours on an area's page (docs/design.md ACC-16), with the client faked, beside what its save
 * sends (PlaceEditScreensTest): its own periods as rows, then the hours of each area above it as text, the
 * nearest first, each named with a link to its page, and who the hours hold for; no hours on a tool's page.
 * And the words the access record gives the reasons of a plan's areas and hours.
 */
final class AreaHoursScreensTest extends AdminScreenTestCase
{
    public function test_the_group_draws_its_own_hours_as_rows_then_those_of_each_area_above_with_a_link_to_it(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $id = A::id('wood');
        $building = ['id' => A::id('building'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Building'];
        $this->api->respond('GET', '/api/v1/areas/'.$id, 200, self::hours([self::period('monday', '09:00', '17:00')], [['area' => $building, 'hours' => [self::period('friday', '18:00', '24:00')]]])
            + PlaceScreensTest::area('wood', 'Wood shop', 'building'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop', 'building')]));

        $page = $this->get('/admin/areas/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Hours', 'name="hours[0][opens]" value="09:00"', '+ Add hours', 'Also limited by', 'Building', 'Friday 6:00 pm – midnight',
            'These hours hold for members. A class&#039;s registration and a session pass keep to the class&#039;s times.', 'Areas inside'], false);
        $this->assertStringContainsString('<a href="http://localhost/admin/areas/'.A::id('building').'">Building</a>:', (string) $page->getContent());
        $page->assertDontSee('Edit hours');

        $tool = A::id('saw');
        $this->api->respond('GET', '/api/v1/tools/'.$tool, 200, PlaceScreensTest::tool('saw', 'Track saw'));
        $this->get('/admin/tools/'.$tool)->assertOk()->assertDontSee('placeHoursGroup', false);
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
