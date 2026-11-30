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
 * Deleting an area with what uses it (docs/design.md ACC-29), with the client faked: Delete on an area's
 * page opens its dialog, which names what moves as the API's preview gives it, each part with how many more
 * the person can't see, names the events and courses whose door kept unlocked is turned off, says how many
 * people are told of the move, says that past events keep the area, and asks "Move what is inside to", offering
 * the areas that may take it and never the area itself or one inside it; the press sends `moveTo`, acts in
 * place and draws the area deleted; a refusal is drawn in the dialog in the API's words; a double booking
 * is drawn with Delete anyway, which sends it allowed; an area nothing uses is asked nothing more; a retire that asks a reauthentication goes through the dialog and
 * is sent again with the area chosen; and Delete is drawn disabled for a person who may not manage areas,
 * and, on the area's page and the Areas page, saying what is lacking where they may not move what is inside.
 */
final class RetireAreaScreensTest extends AdminScreenTestCase
{
    public function test_the_dialog_names_what_moves_offers_the_areas_that_may_take_it_and_sends_move_to_in_place(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view']);
        $id = A::id('wood');
        $page = 'http://localhost/admin/areas/'.$id;
        $wood = PlaceScreensTest::area('wood', 'Wood shop', parent: 'main');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + $wood);
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => [], 'retiredAt' => PlaceScreensTest::moment()] + $wood);
        $this->api->answer('GET', '/api/v1/areas/'.$id.'/retirementPreview', 200, self::preview([
            'areas' => self::part(['room' => 'Wood room']),
            'tools' => self::part(['saw' => 'Table saw']),
            'hardware' => self::part(['door' => 'Shop door reader']),
            'comingEvents' => ['total' => 2, 'items' => [['id' => A::id('night'), 'etag' => '"r1"', 'name' => 'Open shop night', 'nextMeetingStart' => PlaceScreensTest::moment()]]],
            'eventAccess' => self::part(['fair' => 'Maker fair']),
            'courseAccess' => self::part(['lathe' => 'Lathe basics']),
            'certifications' => self::part(['saws' => 'Saw sign-off'], 3),
            'eventUnlocksTurnedOff' => self::part(['fair' => 'Maker fair'], 2),
            'courseUnlocksTurnedOff' => self::part(['lathe' => 'Lathe basics']),
            'notifiedEvents' => 2,
            'notifiedPeople' => 14,
        ], [['fromAge' => 18, 'line' => 'notAtAll']]));
        $seen = A::list([PlaceScreensTest::area('main', 'Main building'), $wood, PlaceScreensTest::area('room', 'Wood room', parent: 'wood'), PlaceScreensTest::area('annex', 'Annex', parent: 'main')]);
        $this->api->answer('GET', '/api/v1/areas', 200, $seen);
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([$wood, PlaceScreensTest::area('room', 'Wood room', parent: 'wood'), PlaceScreensTest::area('annex', 'Annex', parent: 'main')]));
        $this->api->answer('GET', '/api/v1/areas', 200, $seen);
        $this->api->answer('GET', '/api/v1/tools', 200, A::list([]));

        $dialog = $this->get('/admin/areas/'.$id.'/delete');

        self::assertAdminPage($dialog);
        $dialog->assertSeeInOrder(['Delete Wood shop', 'It is kept in the history and can no longer be used.', 'These move to the area you choose:', 'Area: Wood room, with everything inside it', 'Tool: Table saw', 'Hardware: Shop door reader',
            'Event: Open shop night, ', 'and 1 more you can&#039;t see', 'Access of the event Maker fair', 'Access of the course Lathe basics', 'Certification managed here: Saw sign-off', 'and 2 more you can&#039;t see',
            'Keeping the door unlocked is turned off for:', 'Event: Maker fair', 'and 1 more you can&#039;t see', 'Course: Lathe basics', 'Turn it on again on the event or course after the delete.',
            '14 people registered for 2 of these events are told of the move, and may cancel for a full refund.',
            'Past events keep this area as where they were held.', 'Move what is inside to'], false);
        $dialog->assertSee('data-testid="movesAgeLine"', false)->assertSee('Age rules, where the area you choose is less strict: ');
        preg_match_all('/<option value="([^"]*)"/', (string) $dialog->getContent(), $offered);
        $this->assertSame(['', A::id('annex')], $offered[1], 'Only an area the person may manage, never the area itself or one inside it.');
        $this->assertSame(['manageable' => 'true'], array_intersect_key($this->api->callsTo('GET', '/api/v1/areas')[1]['query'], ['manageable' => true]));
        $dialog->assertSee('Each reader keeps working. From then on it lets people in by what the area you choose requires.');

        $this->api->answer('DELETE', '/api/v1/areas/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + $wood);
        $this->call('DELETE', $page, [PlaceAct::DIALOG_FIELD => '1', 'moveTo' => A::id('annex'), 'etag' => PlaceScreensTest::area('wood', 'Wood shop')['etag']], [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->assertSame(['moveTo' => A::id('annex')], $this->api->callsTo('DELETE', '/api/v1/areas/'.$id)[0]['query']);
        $html = (string) $this->get($page, InPlace::read(ShowPlace::WHOLE))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPlace::WHOLE);
        $this->assertStringContainsString('data-testid="placeHeadStatus">Deleted</span>', $parts['placeHead']);
        $this->assertStringNotContainsString('data-testid="retirePlace"', $parts['placeHead']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Area deleted.', $html);
    }

    public function test_a_refusal_is_drawn_in_the_dialog_in_the_apis_words(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view']);
        $id = A::id('wood');
        $wood = PlaceScreensTest::area('wood', 'Wood shop');
        $this->scriptDialog($id, $wood);
        $this->api->answer('DELETE', '/api/v1/areas/'.$id, 422, A::refusal('parentNotAllowed', 'The areas inside can\'t move to that area: they would be more than four levels deep. Choose an area with fewer levels above it.', ['moveTo' => 'Choose another area.']));

        $answer = $this->from('/admin/areas/'.$id.'/delete')->delete('/admin/areas/'.$id, [PlaceAct::DIALOG_FIELD => '1', 'moveTo' => A::id('annex'), 'etag' => PlaceScreensTest::area('wood', 'Wood shop')['etag']]);

        $this->assertBackWithRefusal($answer, '/admin/areas/'.$id.'/delete', 'they would be more than four levels deep', 'retireMoveTo');
    }

    public function test_a_double_booking_is_drawn_in_place_with_delete_it_anyway_which_sends_the_double_booking_allowed(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view']);
        $id = A::id('wood');
        $wood = PlaceScreensTest::area('wood', 'Wood shop');
        $page = 'http://localhost/admin/areas/'.$id.'/delete';
        $this->scriptDialog($id, $wood);
        $words = 'Annex is held then by Open shop night, at the same time.';
        $this->api->answer('DELETE', '/api/v1/areas/'.$id, 409, A::refusal('areaClash', $words, ['meetings' => $words]));
        $this->api->answer('DELETE', '/api/v1/areas/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + $wood);
        $form = [PlaceAct::DIALOG_FIELD => '1', 'moveTo' => A::id('annex'), 'etag' => $wood['etag']];

        $answer = $this->from($page)->delete('/admin/areas/'.$id, $form);
        $answer->assertRedirect($page);
        $dialog = $this->get($page)->assertOk();
        $dialog->assertSee('data-testid="doubleBooking"', false)->assertSee('Annex is held then by Open shop night')->assertSee('Delete anyway');
        $this->assertMatchesRegularExpression('/name="'.PlaceAct::DOUBLE_BOOKING.'" value="1" data-testid="retireAnyway"/', (string) $dialog->getContent());

        $this->from($page)->delete('/admin/areas/'.$id, [...$form, PlaceAct::DOUBLE_BOOKING => '1'])->assertRedirect('/admin/areas/'.$id);
        $sent = $this->api->callsTo('DELETE', '/api/v1/areas/'.$id);
        $this->assertSame([['moveTo' => A::id('annex')], ['moveTo' => A::id('annex'), 'allowDoubleBooking' => 'true']], [$sent[0]['query'], $sent[1]['query']]);
    }

    public function test_an_area_nothing_uses_is_asked_nothing_more_and_sends_no_move_to(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view']);
        $id = A::id('shed');
        $shed = PlaceScreensTest::area('shed', 'Shed');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + $shed);
        $this->api->answer('GET', '/api/v1/areas/'.$id.'/retirementPreview', 200, self::preview([], [['fromAge' => 18, 'line' => 'notAtAll']], false));

        $this->get('/admin/areas/'.$id.'/delete')->assertOk()->assertSee('Nothing uses this area.')->assertSee('Past events keep this area as where they were held.')
            ->assertDontSee('Move what is inside to')->assertDontSee('Age rules')->assertDontSee('data-testid="retireUnlocksOff"', false)->assertDontSee('data-testid="retireNotified"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/areas'), 'No area is asked for.');

        $this->api->answer('DELETE', '/api/v1/areas/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + $shed);
        $this->from('/admin/areas/'.$id.'/delete')->delete('/admin/areas/'.$id, [PlaceAct::DIALOG_FIELD => '1', 'etag' => PlaceScreensTest::area('wood', 'Wood shop')['etag']])->assertRedirect('/admin/areas/'.$id);
        $this->assertSame([], $this->api->callsTo('DELETE', '/api/v1/areas/'.$id)[0]['query']);
    }

    public function test_a_retire_that_asks_a_reauthentication_goes_through_the_dialog_and_is_sent_again_with_move_to(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.delete']);
        $id = A::id('wood');
        $wood = PlaceScreensTest::area('wood', 'Wood shop');
        $this->scriptDialog($id, $wood);
        $form = ['fromDialog' => '1', 'moveTo' => A::id('annex'), 'etag' => $wood['etag']];

        $this->sendThroughReauthentication('DELETE', '/api/v1/areas/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + $wood, '/admin/areas/'.$id.'/delete', 'DELETE', '/admin/areas/'.$id, $form, 'retireArea', ['areaId' => $id])
            ->assertRedirect('/admin/areas/'.$id);
        $sent = $this->api->callsTo('DELETE', '/api/v1/areas/'.$id);
        $this->assertSame([['moveTo' => A::id('annex')], ['moveTo' => A::id('annex')]], [$sent[0]['query'], $sent[1]['query']], 'Sent again with the area chosen.');
    }

    public function test_the_areas_page_draws_delete_disabled_saying_what_is_lacking_for_an_area_whose_tools_or_hardware_may_not_be_moved(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view']);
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
        $page = $this->areaPage(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.delete'], true, false);

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="You do not have permission to move the tools in it\\." data-testid="retirePlace">/', (string) $page->getContent());
    }

    public function test_delete_is_drawn_disabled_saying_so_where_the_hardware_inside_may_not_be_moved(): void
    {
        $page = $this->areaPage(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.hardware.view', 'access.hardwareRelease.view'], false, true);

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="You do not have permission to move the hardware in it\\." data-testid="retirePlace">/', (string) $page->getContent());
    }

    public function test_delete_opens_the_dialog_for_a_person_who_may_move_everything_inside(): void
    {
        $page = $this->areaPage(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.delete'], true, true);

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
     * Script the reads of the dialog for an area with a reader inside, again for every read.
     *
     * @param  string  $id  The area's id.
     * @param  array<string, mixed>  $area  The area as the API answers it.
     */
    private function scriptDialog(string $id, array $area): void
    {
        $this->api->fallback('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + $area);
        $this->api->fallback('GET', '/api/v1/areas/'.$id.'/retirementPreview', 200, self::preview(['hardware' => self::part(['door' => 'Shop door reader'])]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([$area, PlaceScreensTest::area('annex', 'Annex')]));
    }

    /**
     * What deleting an area would move, as the API answers it: every part empty but those given.
     *
     * @param  array<string, array<string, mixed>|int>  $parts  The parts given, by name, and the counts of the people told.
     * @param  list<array{fromAge: int, line: string}>  $ageLines  The age lines.
     * @param  bool  $moveToNeeded  Whether an area must take what moves.
     * @return array<string, mixed>
     */
    private static function preview(array $parts, array $ageLines = [], bool $moveToNeeded = true): array
    {
        $none = ['total' => 0, 'items' => []];

        return ['etag' => '"r1"', 'moveToNeeded' => $moveToNeeded, ...array_fill_keys(['areas', 'tools', 'hardware', 'comingEvents', 'eventAccess', 'courseAccess', 'certifications', 'eventUnlocksTurnedOff', 'courseUnlocksTurnedOff'], $none), 'notifiedEvents' => 0, 'notifiedPeople' => 0, ...$parts, 'ageLines' => $ageLines];
    }

    /**
     * One part of a preview: the records named, and how many in all.
     *
     * @param  array<string, string>  $named  Each record's name, by the word its id is made from.
     * @param  ?int  $total  How many in all; as many as are named where null.
     * @return array<string, mixed>
     */
    private static function part(array $named, ?int $total = null): array
    {
        $items = [];
        foreach ($named as $word => $name) {
            $items[] = ['id' => A::id($word), 'etag' => '"r1"', 'name' => $name];
        }

        return ['total' => $total ?? count($items), 'items' => $items];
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
            'screen' => ['layout' => '', 'values' => new \stdClass], 'demonstration' => null, 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'unlock' => null, 'unlockedFor' => null, 'cannotUnlockReason' => null, 'settings' => new \stdClass, 'webhookSubscription' => null, 'key' => null, 'addedBy' => null,
        ];
    }
}
