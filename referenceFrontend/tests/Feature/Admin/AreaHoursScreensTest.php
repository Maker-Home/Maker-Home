<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\AnswerModal;
use App\Support\Admin\AccessRecordWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Hours card on an area's page (docs/design.md ACC-16), with the client faked: its own periods in
 * words, or "Every hour", then the hours of each area above it, the nearest first, each named with a link
 * to its page, and who the hours hold for; Edit hours, which opens the same rows as a plan's in a modal
 * and whose save sends them whole with the area's version tag through the reauthentication and redraws
 * the card in place; a save over another change, an area above's included, drawn again in place with the
 * hours as they now stand; Edit drawn disabled for a person who may not manage the area, and left out on a
 * deleted one; no card on a tool's page. And the words the access record gives the reasons of a plan's
 * areas and hours.
 */
final class AreaHoursScreensTest extends AdminScreenTestCase
{
    /** The version tag of the area as the API answers it. */
    private const string TAG = '"rd36b7b3110816836da70cca8c8386b79"';

    /** The version tag of the area after an area above changed its hours. */
    private const string NEWER = '"r0000000000000000000000000000beef"';

    public function test_the_card_draws_its_own_hours_then_those_of_each_area_above_with_a_link_to_it(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $id = A::id('wood');
        $building = ['id' => A::id('building'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Building'];
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, self::hours([self::period('monday', '09:00', '17:00')], [['area' => $building, 'hours' => [self::period('friday', '18:00', '24:00')]]])
            + PlaceScreensTest::area('wood', 'Wood shop', 'building'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop', 'building')]));

        $page = $this->get('/admin/areas/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Facts', 'Hours', 'Edit hours', 'Monday 9:00 am – 5:00 pm', 'Also limited by', 'Building', 'Friday 6:00 pm – midnight',
            'These hours hold for members. A class&#039;s registration and a class pass keep to the class&#039;s times.', 'Areas inside'], false);
        $page->assertSee('href="http://localhost/admin/areas/'.$id.'/hours/edit" data-mh-modal data-mh-target="placeHead placeRequires placeHours" data-testid="editHours">Edit hours</a>', false);
        $card = InPlace::part((string) $page->getContent(), 'placeHours');
        $this->assertStringContainsString('<a href="http://localhost/admin/areas/'.A::id('building').'">Building</a>:', $card);
        $this->assertStringNotContainsString('Every hour', $card);
    }

    public function test_an_area_with_no_hours_says_every_hour_and_a_tools_page_has_no_hours_card(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage', 'access.tool.view']);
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

    public function test_edit_hours_draws_the_areas_rows_and_add_under_them(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $id = A::id('wood');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, self::hours([self::period('saturday', '08:00', '22:00')]) + PlaceScreensTest::area('wood', 'Wood shop'));

        $form = $this->get('/admin/areas/'.$id.'/hours/edit');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Hours of Wood shop', 'These hours hold for every tool and area inside Wood shop.', 'Use 24-hour time', 'Day', 'Remove', '+ Add hours', 'Save']);
        $html = (string) $form->getContent();
        $this->assertStringContainsString('name="hours[0][opens]" value="08:00"', $html);
        $this->assertStringNotContainsString('name="hours[1][opens]"', $html, 'No empty row where the area has hours.');
        $this->assertStringContainsString('<section class="mh-modal-page mh-modal-page--full"', $html, 'A form of rows is full width.');
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false)->assertSee('action="http://localhost/admin/areas/'.$id.'/hours"', false)->assertSee('name="_method" value="PUT"', false);
    }

    public function test_with_script_off_add_hours_saves_nothing_and_draws_the_rows_typed_and_one_more(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $id = A::id('wood');
        $this->api->fallback('GET', '/api/v1/areas/'.$id, 200, self::hours([]) + PlaceScreensTest::area('wood', 'Wood shop'));

        $this->put('/admin/areas/'.$id.'/hours', ['hours' => [0 => ['dayOfWeek' => 'friday', 'opens' => '18:00', 'closes' => '22:00']], 'etag' => self::TAG, 'mhRepeater' => 'add hours'])
            ->assertRedirect('/admin/areas/'.$id.'/hours/edit');

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/hours'), 'Add saves nothing.');
        $html = (string) $this->get('/admin/areas/'.$id.'/hours/edit')->assertOk()->getContent();
        $this->assertStringContainsString('name="hours[0][opens]" value="18:00"', $html);
        $this->assertStringContainsString('name="hours[1][opens]" value=""', $html);
    }

    public function test_save_sends_the_rows_whole_through_the_reauthentication_and_redraws_the_card_in_place(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $id = A::id('wood');
        $page = 'http://localhost/admin/areas/'.$id;
        $after = self::hours([self::period('monday', '09:00', '21:00')]) + PlaceScreensTest::area('wood', 'Wood shop');
        $input = ['hours' => [0 => ['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '21:00'], 1 => ['dayOfWeek' => 'monday', 'opens' => '', 'closes' => '']], 'etag' => self::TAG];

        $this->sendThroughReauthentication('PUT', '/api/v1/areas/'.$id.'/hours', 200, $after, '/admin/areas/'.$id.'/hours/edit', 'PUT', '/admin/areas/'.$id.'/hours',
            $input, 'setAreaHours', ['areaId' => $id])
            ->assertRedirect('/admin/areas/'.$id);
        $calls = $this->api->callsTo('PUT', '/api/v1/areas/'.$id.'/hours');
        $this->assertSame(['hours' => [['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '21:00']]], $calls[1]['body']);
        $this->assertSame([self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $calls), 'The form kept through the dialog sends the tag it was drawn with.');

        $this->api->answer('PUT', '/api/v1/areas/'.$id.'/hours', 200, $after);
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, $after);
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));
        $this->call('PUT', '/admin/areas/'.$id.'/hours', $input, [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $redrawn = $this->get($page, InPlace::read('placeHours'))->assertOk();

        $this->assertStringContainsString('Monday 9:00 am – 9:00 pm', InPlace::part((string) $redrawn->getContent(), 'placeHours'));
        $redrawn->assertSee('data-mh-notice data-testid="done">Hours saved.</div>', false);
    }

    public function test_a_save_after_an_area_above_changed_is_drawn_again_with_the_hours_as_they_now_stand(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $id = A::id('wood');
        $this->api->answer('PUT', '/api/v1/areas/'.$id.'/hours', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['etag' => self::NEWER] + self::hours([self::period('tuesday', '10:00', '12:00')]) + PlaceScreensTest::area('wood', 'Wood shop'));

        $this->put('/admin/areas/'.$id.'/hours', ['hours' => [0 => ['dayOfWeek' => 'monday', 'opens' => '07:00', 'closes' => '09:00']], 'etag' => self::TAG])
            ->assertRedirect('/admin/areas/'.$id.'/hours/edit');

        $form = $this->get('/admin/areas/'.$id.'/hours/edit')->assertOk();
        $form->assertSeeInOrder(['Someone changed this since you opened it. Open it again and make your change there.', 'Current hours: Tuesday 10:00 am – 12:00 pm.', 'Day']);
        $form->assertSee('name="hours[0][opens]" value="07:00"', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
    }

    public function test_edit_hours_is_drawn_disabled_for_who_may_not_manage_the_area(): void
    {
        $this->signInHolding(['access.area.view']);
        $id = A::id('wood');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, self::hours([]) + PlaceScreensTest::area('wood', 'Wood shop'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));

        $page = $this->get('/admin/areas/'.$id)->assertOk();

        PlaceScreensTest::assertDrawnDisabled($page, 'editHours');
        $page->assertDontSee('/hours/edit"', false);
    }

    public function test_a_deleted_area_shows_its_card_and_no_edit_hours(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $id = A::id('wood');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + self::hours([]) + PlaceScreensTest::area('wood', 'Wood shop'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));

        $this->get('/admin/areas/'.$id)->assertOk()->assertSee('Every hour')->assertDontSee('data-testid="editHours"', false);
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
