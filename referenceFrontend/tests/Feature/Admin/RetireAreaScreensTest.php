<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Places\PlaceAct;
use App\Http\Controllers\Admin\Places\ShowPlace;
use App\Http\Middleware\AnswerModal;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Deleting an area with what is inside it (docs/design.md ACC-29), with the client faked: Delete on an
 * area's page opens its dialog, which names what moves and asks "Move what is inside to", offering the
 * areas that may take it and never the area itself or one inside it; the press sends `moveTo`, acts in
 * place and draws the area deleted; a refusal is drawn in the dialog in the API's words; an area with
 * nothing inside is asked nothing more; a retire that asks a reauthentication goes through the dialog and
 * is sent again with the area chosen; and Delete is drawn disabled for a person who may not manage areas,
 * and, on the area's page and the Areas page, saying what is lacking where they may not move what is inside.
 */
final class RetireAreaScreensTest extends AdminScreenTestCase
{
    public function test_the_dialog_names_what_moves_offers_the_areas_that_may_take_it_and_sends_move_to_in_place(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage', 'access.tool.view', 'access.hardware.view']);
        $id = A::id('wood');
        $page = 'http://localhost/admin/areas/'.$id;
        $wood = PlaceScreensTest::area('wood', 'Wood shop', parent: 'main');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => [self::piece('door', 'Shop door reader')]] + $wood);
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => [], 'retiredAt' => PlaceScreensTest::moment()] + $wood);
        $seen = A::list([PlaceScreensTest::area('main', 'Main building'), $wood, PlaceScreensTest::area('room', 'Wood room', parent: 'wood'), PlaceScreensTest::area('annex', 'Annex', parent: 'main')]);
        $this->api->answer('GET', '/api/v1/areas', 200, $seen);
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([$wood, PlaceScreensTest::area('room', 'Wood room', parent: 'wood'), PlaceScreensTest::area('annex', 'Annex', parent: 'main')]));
        $this->api->answer('GET', '/api/v1/areas', 200, $seen);
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('saw', 'Table saw', area: ['id' => $id, 'etag' => '"r780ca3c4b272090fed6272e0296af927"', 'name' => 'Wood shop'])]));
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([]));

        $dialog = $this->get('/admin/areas/'.$id.'/delete');

        self::assertAdminPage($dialog);
        $dialog->assertSeeInOrder(['Delete Wood shop', 'It is kept in the history and can no longer be used.', 'These move to the area you choose:', 'Area: Wood room', 'Tool: Table saw', 'Hardware: Shop door reader', 'Move what is inside to']);
        preg_match_all('/<option value="([^"]*)"/', (string) $dialog->getContent(), $offered);
        $this->assertSame(['', A::id('annex')], $offered[1], 'Only an area the person may manage, never the area itself or one inside it.');
        $this->assertSame(['manageable' => 'true'], array_intersect_key($this->api->callsTo('GET', '/api/v1/areas')[1]['query'], ['manageable' => true]));
        $dialog->assertSee('Each reader keeps working. From then on it lets people in by what the area you choose requires.');

        $this->api->answer('DELETE', '/api/v1/areas/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + $wood);
        $this->call('DELETE', $page, [PlaceAct::DIALOG_FIELD => '1', 'moveTo' => A::id('annex'), 'etag' => PlaceScreensTest::area('wood', 'Wood shop')['etag']], [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->assertSame(['moveTo' => A::id('annex')], $this->api->callsTo('DELETE', '/api/v1/areas/'.$id)[0]['query']);
        $html = (string) $this->get($page, InPlace::read(ShowPlace::WHOLE))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPlace::WHOLE);
        $this->assertStringContainsString('Area, deleted.', $parts['placeHead']);
        $this->assertStringNotContainsString('data-testid="retirePlace"', $parts['placeHead']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Area deleted.', $html);
    }

    public function test_a_refusal_is_drawn_in_the_dialog_in_the_apis_words(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage', 'access.tool.view', 'access.hardware.view']);
        $id = A::id('wood');
        $wood = PlaceScreensTest::area('wood', 'Wood shop');
        $this->api->fallback('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + $wood);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([$wood, PlaceScreensTest::area('room', 'Wood room', parent: 'wood'), PlaceScreensTest::area('annex', 'Annex')]));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        $this->api->answer('DELETE', '/api/v1/areas/'.$id, 422, A::refusal('parentNotAllowed', 'The areas inside can\'t move to that area: they would be more than four levels deep. Choose an area with fewer levels above it.', ['moveTo' => 'Choose another area.']));

        $answer = $this->from('/admin/areas/'.$id.'/delete')->delete('/admin/areas/'.$id, [PlaceAct::DIALOG_FIELD => '1', 'moveTo' => A::id('annex'), 'etag' => PlaceScreensTest::area('wood', 'Wood shop')['etag']]);

        $this->assertBackWithRefusal($answer, '/admin/areas/'.$id.'/delete', 'they would be more than four levels deep', 'retireMoveTo');
    }

    public function test_an_area_with_nothing_inside_is_asked_nothing_more_and_sends_no_move_to(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage', 'access.tool.view', 'access.hardware.view']);
        $id = A::id('shed');
        $shed = PlaceScreensTest::area('shed', 'Shed');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + $shed);
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([$shed]));
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([]));

        $this->get('/admin/areas/'.$id.'/delete')->assertOk()->assertSee('Nothing is inside this area.')->assertDontSee('Move what is inside to');

        $this->api->answer('DELETE', '/api/v1/areas/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + $shed);
        $this->from('/admin/areas/'.$id.'/delete')->delete('/admin/areas/'.$id, [PlaceAct::DIALOG_FIELD => '1', 'etag' => PlaceScreensTest::area('wood', 'Wood shop')['etag']])->assertRedirect('/admin/areas/'.$id);
        $this->assertSame([], $this->api->callsTo('DELETE', '/api/v1/areas/'.$id)[0]['query']);
    }

    public function test_a_retire_that_asks_a_reauthentication_goes_through_the_dialog_and_is_sent_again_with_move_to(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage', 'access.tool.view', 'access.hardware.view', 'access.hardware.manage']);
        $id = A::id('wood');
        $wood = PlaceScreensTest::area('wood', 'Wood shop');
        $this->api->fallback('GET', '/api/v1/areas/'.$id, 200, ['hardware' => [self::piece('door', 'Shop door reader')]] + $wood);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([$wood, PlaceScreensTest::area('annex', 'Annex')]));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        $form = ['fromDialog' => '1', 'moveTo' => A::id('annex'), 'etag' => $wood['etag']];

        $this->sendThroughReauthentication('DELETE', '/api/v1/areas/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + $wood, '/admin/areas/'.$id.'/delete', 'DELETE', '/admin/areas/'.$id, $form, 'retireArea', ['areaId' => $id])
            ->assertRedirect('/admin/areas/'.$id);
        $sent = $this->api->callsTo('DELETE', '/api/v1/areas/'.$id);
        $this->assertSame([['moveTo' => A::id('annex')], ['moveTo' => A::id('annex')]], [$sent[0]['query'], $sent[1]['query']], 'Sent again with the area chosen.');
    }

    public function test_the_areas_page_draws_delete_disabled_saying_what_is_lacking_for_an_area_whose_tools_or_hardware_may_not_be_moved(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage', 'access.tool.view', 'access.hardware.view']);
        $wood = PlaceScreensTest::area('wood', 'Wood shop');
        $shed = PlaceScreensTest::area('shed', 'Shed');
        $room = PlaceScreensTest::area('room', 'Paint room');
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([$room, $shed, $wood]));
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('saw', 'Table saw', area: ['id' => A::id('wood'), 'etag' => '"r780ca3c4b272090fed6272e0296af927"', 'name' => 'Wood shop'])]));
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([['location' => ['type' => 'area', 'id' => A::id('room'), 'etag' => '"r15ce9ab954e46e13734079096b387fcc"', 'name' => 'Paint room']] + self::piece('door', 'Room reader')]));

        $html = (string) $this->get('/admin/areas')->assertOk()->getContent();

        preg_match_all('/<button type="button" [^>]*disabled(?:="")? title="([^"]*)" data-testid="retirePlace">/', $html, $disabled);
        $this->assertSame(['You do not have permission to move the hardware in it.', 'You do not have permission to move the tools in it.'], $disabled[1], 'Paint room for its reader, Wood shop for its tool, by name.');
        $this->assertStringContainsString('href="http://localhost/admin/areas/'.A::id('shed').'/delete"', $html, 'An area with nothing to move offers Delete.');
    }

    public function test_delete_is_drawn_disabled_for_a_person_who_may_not_manage_areas(): void
    {
        $this->signInHolding(['access.area.view']);
        $id = A::id('wood');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + PlaceScreensTest::area('wood', 'Wood shop'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));

        $page = $this->get('/admin/areas/'.$id);

        PlaceScreensTest::assertDrawnDisabled($page, 'retirePlace');
        $page->assertDontSee('/delete"', false);
    }

    public function test_delete_is_drawn_disabled_saying_so_where_the_tools_inside_may_not_be_moved(): void
    {
        $page = $this->areaPage(['access.area.view', 'access.area.manage', 'access.tool.view', 'access.hardware.view', 'access.hardware.manage'], true, false);

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="You do not have permission to move the tools in it\\." data-testid="retirePlace">/', (string) $page->getContent());
    }

    public function test_delete_is_drawn_disabled_saying_so_where_the_hardware_inside_may_not_be_moved(): void
    {
        $page = $this->areaPage(['access.area.view', 'access.area.manage', 'access.tool.view', 'access.tool.manage', 'access.hardware.view'], false, true);

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="You do not have permission to move the hardware in it\\." data-testid="retirePlace">/', (string) $page->getContent());
    }

    public function test_delete_opens_the_dialog_for_a_person_who_may_move_everything_inside(): void
    {
        $page = $this->areaPage(['access.area.view', 'access.area.manage', 'access.tool.view', 'access.tool.manage', 'access.hardware.view', 'access.hardware.manage'], true, true);

        $page->assertSee('href="http://localhost/admin/areas/'.A::id('wood').'/delete"', false);
    }

    /**
     * An area's page, drawn for a person holding some permissions, with a tool and a reader inside or not.
     *
     * @param  list<string>  $permissions  What the person holds.
     * @param  bool  $tool  Whether a tool is in it.
     * @param  bool  $reader  Whether a reader is located at it.
     * @return TestResponse<Response>
     */
    private function areaPage(array $permissions, bool $tool, bool $reader): TestResponse
    {
        $id = A::id('wood');
        $wood = PlaceScreensTest::area('wood', 'Wood shop');
        $this->signInHolding($permissions);
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => $reader ? [self::piece('door', 'Shop door reader')] : []] + $wood);
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([$wood]));
        $this->api->answer('GET', '/api/v1/tools', 200, A::list($tool ? [PlaceScreensTest::tool('saw', 'Table saw', area: ['id' => $id, 'etag' => '"r780ca3c4b272090fed6272e0296af927"', 'name' => 'Wood shop'])] : []));

        return $this->get('/admin/areas/'.$id)->assertOk();
    }

    /**
     * A reader as the API answers it, online and located nowhere.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function piece(string $word, string $name): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rd36b7b3110816836da70cca8c8386b79"', 'name' => $name, 'createdAt' => PlaceScreensTest::moment(), 'type' => 'reader', 'credentialTypes' => ['badge', 'classPass'], 'location' => null, 'area' => null, 'inService' => true, 'outOfServiceReason' => null,
            'state' => 'online', 'lastSeenAt' => null, 'software' => null, 'release' => null, 'releaseNotTaken' => null, 'faults' => [], 'faultsReportedAt' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass], 'demonstration' => null, 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'key' => null, 'addedBy' => null,
        ];
    }
}
