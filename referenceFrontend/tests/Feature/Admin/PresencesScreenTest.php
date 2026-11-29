<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Presences\ListPresences;
use App\Support\Hardware\PresenceWords;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Feature\Hardware\HardwarePagesTest as H;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's Who's here page (docs/design.md HW-10, SEC-67), with the client faked: the entry of the
 * Access group, offered to a person who may read who is in the building and drawn disabled for anyone
 * else; each row's name, a link to the person's page only where the answer gives their id and the caller
 * may read people, plain text otherwise, its area and its last scan; the list drawn with no part that
 * reads itself again; the links that filter by an area at the top, each redrawing the list in place and as
 * a page; the empty list; and a refused list drawn in the list's place.
 */
final class PresencesScreenTest extends AdminScreenTestCase
{
    public function test_each_row_names_the_person_their_area_and_their_last_scan_and_links_only_where_the_answer_gives_an_id(): void
    {
        $this->signInHolding(['access.presence.view', 'members.person.view']);
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([H::presence('Robin T.', 'personRobin'), H::presence('Sam K.', null, 'annex', 'Annex')]));

        $page = $this->get('/admin/presences');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, e(PresenceWords::TITLE));
        $page->assertSeeInOrder([PresenceWords::TITLE, PresenceWords::ADMIN_LINE, 'Name', 'Area', 'Last scan', 'Robin T.', 'Main building', 'Sam K.', 'Annex']);
        $page->assertSee('<a href="'.route('admin.people.show', ['personId' => A::id('personRobin')]).'">Robin T.</a>', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'href="http://localhost/admin/people/'), 'Sam K. has no id in the answer, so no link.');
        $page->assertSee('<time datetime=', false);
        $page->assertSee('<div id="'.ListPresences::LIST.'" data-mh-part>', false)->assertDontSee('data-mh-read-again', false);
        $page->assertDontSee('data-testid="presenceAreas"', false);
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/presences')[0]['query']);
    }

    public function test_a_name_the_caller_may_not_open_is_plain_text_with_no_read_of_the_person(): void
    {
        $this->signInHolding(['access.presence.view']);
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([H::presence('Robin T.', 'personRobin')]));

        $page = $this->get('/admin/presences')->assertOk();

        $page->assertSee('Robin T.');
        $this->assertSame(0, substr_count((string) $page->getContent(), 'href="http://localhost/admin/people/'), 'No link leads to a page the server would refuse.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.A::id('personRobin')), 'The page reads no person for it.');
    }

    public function test_the_links_of_the_areas_at_the_top_filter_the_list_in_place_and_as_a_page(): void
    {
        foreach ([true, false] as $inPlace) {
            $this->api->forgetAnswers();
            $this->signInHolding(['access.presence.view', 'access.area.view']);
            $this->api->answer('GET', '/api/v1/areas', 200, A::list([
                PlaceScreensTest::area('main', 'Main building'), PlaceScreensTest::area('wood', 'Wood shop', parent: 'main'),
                PlaceScreensTest::area('annex', 'Annex'), ['retiredAt' => PlaceScreensTest::moment()] + PlaceScreensTest::area('old', 'Old site'),
            ]));
            $this->api->answer('GET', '/api/v1/presences', 200, A::list([H::presence('Sam K.', null, 'annex', 'Annex')]));
            $address = route('admin.presences', ['areaId' => A::id('annex')]);

            $html = (string) ($inPlace ? $this->get($address, InPlace::read(ListPresences::LIST)) : $this->get($address))->assertOk()->getContent();

            $list = InPlace::part($html, ListPresences::LIST);
            $chips = HTMLDocument::createFromString($list, LIBXML_NOERROR)->querySelectorAll('.mh-chip');
            $this->assertSame([PresenceWords::ALL, 'Main building', 'Annex'], array_map(static fn (Element $chip): string => $chip->textContent ?? '', iterator_to_array($chips)), 'All first, then each area at the top that is not retired.');
            foreach ($chips as $chip) {
                $this->assertSame(ListPresences::LIST, $chip->getAttribute('data-mh-target'));
            }
            $this->assertSame(route('admin.presences'), $chips[0]->getAttribute('href'));
            $this->assertSame($address, $chips[2]->getAttribute('href'));
            $this->assertSame('true', $chips[2]->getAttribute('aria-current'), 'The area filtered by is the one shown chosen.');
            $this->assertStringContainsString('Sam K.', $list);
            $last = array_last($this->api->callsTo('GET', '/api/v1/presences'));
            $this->assertNotNull($last);
            $this->assertSame(['areaId' => A::id('annex'), 'limit' => '200'], $last['query']);
        }
    }

    public function test_an_empty_list_says_nobody_is_in_the_building(): void
    {
        $this->signInHolding(['access.presence.view']);
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([]));

        $page = $this->get('/admin/presences');

        self::assertAdminPage($page);
        $page->assertSee(PresenceWords::NOBODY)->assertDontSee('data-testid="presence"', false);
    }

    public function test_a_refused_list_is_drawn_in_the_lists_place_and_the_entry_is_drawn_disabled_for_a_person_without_the_permission(): void
    {
        $this->signInHolding(['access.accessRecord.view', 'access.toolSession.view']);
        $this->api->answer('GET', '/api/v1/presences', 403, A::refusal('permissionMissing', 'You may not see who is in the building.', permission: 'access.presence.view'));

        $page = $this->get('/admin/presences');

        self::assertAdminPage($page, 403);
        self::assertMenuDisables($page, PresenceWords::TITLE);
        $this->assertStringContainsString('You may not see who is in the building.', InPlace::part((string) $page->getContent(), ListPresences::LIST));
    }

    public function test_the_hardware_page_lists_a_wall_display_by_the_words_of_its_type(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $this->api->answer('GET', '/api/v1/hardware', 200, A::list([H::hardware()]));
        $this->api->answer('GET', '/api/v1/hardwareReleases', 200, A::list([]));

        $page = $this->get('/admin/hardware');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Front screen', 'Wall display']);
    }

    public function test_the_page_drawn_with_its_permission_alone_leaves_out_no_control_and_nobody_signed_in_is_sent_to_sign_in(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/presences', [PermissionKey::AccessPresenceView], function (): void {
            $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('main', 'Main building'), PlaceScreensTest::area('annex', 'Annex')]));
            $this->api->answer('GET', '/api/v1/presences', 200, A::list([H::presence('Robin T.', 'personRobin')]));
        });

        $this->flushSession();
        $this->api->forgetAnswers();
        $before = count($this->api->callsTo('GET', '/api/v1/presences'));
        $this->get('/admin/presences')->assertRedirectContains('/signIn?returnTo=');
        $this->assertCount($before, $this->api->callsTo('GET', '/api/v1/presences'), 'Nothing is read for nobody.');
    }
}
