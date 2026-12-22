<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Hardware\ChangeHardware;
use App\Http\Controllers\Admin\Hardware\HardwareList;
use App\Http\Controllers\Admin\Hardware\ShowHardware;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\HardwareWords;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Contracts\Session\Session;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A piece of hardware's page, which is its form (docs/design.md HW-5, ACC-24, R519, INT-14, ADM-1, D317), with
 * the client faked: under the record head, with Save and the acts in More, stepping through the Hardware page
 * when opened from it, whose rows lead to it and hold no act; the groups Name, Location (the areas as their
 * tree with each area's tools beneath it), Reads and Screen, drawn from the piece; each group sent only where it changed, Location and Reads first,
 * since each asks the reauthentication, and that asked only where its group changed and before anything is
 * saved; the calls in their order, each with the tag the one before answered; a later call refused after an
 * earlier one saved; every group disabled and never sent without the permission to manage hardware, and
 * Location without the permissions to see tools and areas; and the old Edit and the forms of Move, Reads and
 * Edit screen gone.
 */
final class HardwarePageTest extends AdminScreenTestCase
{
    /** The piece's tag as the form is drawn with it. */
    private const string TAG = '"r20fcd0d208b55b94bdcadd531e3c3dc7"';

    /** The piece's tag as the first call of a save answers it. */
    private const string TAG_ONE = '"r0b1c2d3e4f5061728394a5b6c7d8e9f0"';

    /** The piece's tag as the second call of a save answers it. */
    private const string TAG_TWO = '"r1c2d3e4f5061728394a5b6c7d8e9f0a1"';

    /** The piece's tag as the third call of a save answers it. */
    private const string TAG_THREE = '"r2d3e4f5061728394a5b6c7d8e9f0a1b2"';

    /** Everything a person who runs the hardware holds. */
    private const array MANAGER = ['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.delete', 'access.tool.view', 'access.area.view'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/hardwareReleases', 200, A::list([]));
    }

    public function test_edit_draws_each_group_from_the_piece_with_the_areas_as_their_tree_and_where_it_is_chosen(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());

        $page = $this->get(self::page())->assertOk();

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSee('action="http://localhost/admin/hardware/'.A::id('front').'"', false)->assertSee('name="_method" value="PATCH"', false)->assertDontSee('data-mh-modal-width', false);
        $page->assertSeeInOrder(['data-testid="recordHead"', 'Front door', 'data-testid="sectionDetails"', 'Name', 'Location', 'Reads', 'Screen', 'Lines', 'About it'], false);
        $head = InPlace::part($html, ShowHardware::HEAD);
        $this->assertStringContainsString('form="'.ShowHardware::FORM_ID.'"', $head, 'Save stands in the head and sends the page\'s form.');
        $this->assertStringContainsString('href="http://localhost/admin/hardware" title="Back to Hardware" data-testid="back"', $head, 'Opened directly, Back alone leads to the Hardware page.');
        $this->assertStringContainsString('data-testid="retireHardware"', $head, 'Delete stands in More.');
        $this->assertStringNotContainsString('>Edit<', $html, 'There is no Edit.');
        $this->assertSame('Front door', self::element($html, '#hardwareEditName')->getAttribute('value'));
        $options = array_map(static fn (Element $option): array => [$option->getAttribute('value'), trim((string) $option->textContent, " \u{00A0}"), $option->hasAttribute('selected')],
            iterator_to_array(self::element($html, '#hardwareEditLocation')->querySelectorAll('option')));
        $this->assertSame([
            ['', 'None', false],
            ['area:'.A::id('main'), 'Main building', false],
            ['area:'.A::id('wood'), 'Wood shop', true],
            ['tool:'.A::id('laser'), 'Laser engraver (tool)', false],
        ], array_values(array_filter($options, static fn (array $option): bool => $option[1] !== 'Spare saw (tool)')), 'Each area under the one it is inside, its tools beneath it, where it is now chosen.');
        $page->assertSeeInOrder(['value="badge" checked', 'value="sessionPass" checked'], false)->assertDontSee('value="accessCard" checked', false);
        $this->assertSame('welcome', self::element($html, '#screenLayout')->getAttribute('value'));
        $this->assertSame('heading', self::element($html, '#lineName0')->getAttribute('value'));
        $this->assertSame('Hello', self::element($html, '#lineText0')->getAttribute('value'));
        $this->assertCount(0, HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('form[data-testid="hardwareEditForm"] fieldset[disabled]'), 'Nothing is disabled for a person who may change it all.');
        $this->assertStringNotContainsString('data-testid="hardwareSettings"', $html, 'A type that states no settings draws none.');
    }

    public function test_the_screen_of_a_wall_display_is_one_choice_of_its_layouts_and_its_save_sends_no_lines(): void
    {
        $this->signInHolding(self::MANAGER);
        $wall = ['type' => 'wallDisplay', 'credentialTypes' => [], 'screen' => ['layout' => 'upcomingSessions', 'values' => new \stdClass, 'url' => null]] + self::piece();
        $this->scriptForm($wall);
        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $select = self::element($html, '#screenLayout');
        $this->assertSame('SELECT', $select->tagName);
        $options = array_map(static fn (Element $option): array => [$option->getAttribute('value'), trim((string) $option->textContent), $option->hasAttribute('selected')], iterator_to_array($select->querySelectorAll('option')));
        $this->assertSame([['', 'None', false], ['whosHere', "Who's here", false], ['upcomingSessions', 'Upcoming sessions', true], ['whosHereAndUpcomingSessions', "Who's here and upcoming sessions", false], ['signAgreement', 'Sign an agreement', false], [ChangeHardware::WEB_PAGE, 'Web page', false]], $options);
        $this->assertStringNotContainsString('name="lineName0"', $html);
        $this->api->respond('PUT', '/api/v1/hardware/'.A::id('front').'/screen', 200, ['screen' => ['layout' => 'whosHere', 'values' => new \stdClass, 'url' => null]] + $wall);

        $this->patch(self::page(), ['layout' => 'whosHere'] + self::fieldsOf($html))->assertRedirect(self::page());

        $this->assertSame(['PUT /api/v1/hardware/'.A::id('front').'/screen'], $this->changes());
        $this->assertSame(['layout' => 'whosHere', 'values' => []], $this->api->callsTo('PUT', '/api/v1/hardware/'.A::id('front').'/screen')[0]['body']);
    }

    public function test_web_page_shows_its_address_only_by_its_choice_and_save_sends_the_address_with_no_layout(): void
    {
        $this->signInHolding(self::MANAGER);
        $wall = ['type' => 'wallDisplay', 'credentialTypes' => [], 'screen' => ['layout' => 'whosHere', 'values' => new \stdClass, 'url' => null]] + self::piece();
        $this->scriptForm($wall);
        // The read after the save: the route's answers are given in turn, the last one kept.
        $this->scriptForm(['screen' => ['layout' => '', 'values' => new \stdClass, 'url' => 'https://example.org/news']] + $wall);
        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $group = self::element($html, '[data-testid="screenUrlGroup"]');
        $this->assertSame('layout:'.ChangeHardware::WEB_PAGE, $group->getAttribute('data-mh-shown-when'), 'Address is shown by the choice Web page alone.');
        $this->assertSame('url', self::element($html, '#screenUrl')->getAttribute('type'));
        $this->assertStringNotContainsString('<iframe', $html, 'The page loads no web page.');
        $this->api->respond('PUT', '/api/v1/hardware/'.A::id('front').'/screen', 200, ['screen' => ['layout' => '', 'values' => new \stdClass, 'url' => 'https://example.org/news']] + $wall);

        $this->patch(self::page(), ['layout' => ChangeHardware::WEB_PAGE, 'url' => ' https://example.org/news '] + self::fieldsOf($html))->assertRedirect(self::page());

        $this->assertSame(['layout' => '', 'values' => [], 'url' => 'https://example.org/news'], $this->api->callsTo('PUT', '/api/v1/hardware/'.A::id('front').'/screen')[0]['body']);
        $drawn = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertTrue(self::element($drawn, '#screenLayout option[value="'.ChangeHardware::WEB_PAGE.'"]')->hasAttribute('selected'), 'A piece showing a web page is drawn with Web page chosen.');
        $this->assertSame('https://example.org/news', self::element($drawn, '#screenUrl')->getAttribute('value'));
    }

    public function test_the_head_says_what_the_piece_shows_since_when_and_that_its_page_is_not_answering(): void
    {
        $this->signInHolding(self::MANAGER);
        $since = CarbonImmutable::now('UTC')->subMinutes(20)->format('Y-m-d\TH:i:s\Z');
        $wall = ['etag' => '"r5828c38a31b939a804882f105d8a0836"', 'type' => 'wallDisplay', 'credentialTypes' => [], 'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => 'https://example.org/news'],
            'showing' => ['url' => 'https://example.org/news', 'since' => $since], 'faults' => [['code' => 'pageNotAnswering', 'part' => 'page', 'text' => 'Not answering since 2:40 PM: https://example.org/news']]] + self::piece();
        $this->scriptForm($wall);
        // The second read: the route's answers are given in turn, the last one kept.
        $this->scriptForm(['etag' => '"rd8c13b9c8a8d5e2fef551a60f0b15670"', 'showing' => ['url' => 'http://127.0.0.1:8480/', 'since' => $since], 'screen' => ['layout' => 'whosHere', 'values' => new \stdClass, 'url' => null], 'faults' => [], 'state' => 'offline'] + $wall);

        $head = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), ShowHardware::HEAD);

        $this->assertStringContainsString('Showing https://example.org/news since', $head);
        $this->assertStringContainsString('Not answering since 2:40 PM', $head);
        $offline = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), ShowHardware::HEAD);
        $this->assertStringContainsString("Last reported showing Who's here at", $offline, 'The program\'s own page is named by its screen.');
        $this->assertStringNotContainsString('Not answering', $offline);
    }

    public function test_the_head_names_sign_an_agreement_by_its_screen_and_says_nothing_shown_while_the_browser_is_not_running(): void
    {
        $this->signInHolding(self::MANAGER);
        $since = CarbonImmutable::now('UTC')->subMinutes(20)->format('Y-m-d\TH:i:s\Z');
        $station = ['etag' => '"r5828c38a31b939a804882f105d8a0836"', 'type' => 'wallDisplay', 'credentialTypes' => [], 'screen' => ['layout' => 'signAgreement', 'values' => new \stdClass, 'url' => null],
            'showing' => ['url' => 'https://members.example.org/hardware', 'since' => $since], 'faults' => []] + self::piece();
        $this->scriptForm($station);
        $this->scriptForm(['etag' => '"rd8c13b9c8a8d5e2fef551a60f0b15670"', 'faults' => [['code' => 'browserNotRunning', 'part' => 'browser', 'text' => 'The kiosk browser is not running: its service is inactive']]] + $station);

        $head = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), ShowHardware::HEAD);
        $stopped = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertStringContainsString('Showing Sign an agreement since', $head);
        $this->assertStringContainsString('The kiosk browser is not running', $stopped);
        $this->assertStringNotContainsString('Showing', InPlace::part($stopped, ShowHardware::HEAD));
    }

    public function test_settings_are_drawn_from_the_types_list_and_a_save_sends_them_whole(): void
    {
        $this->signInHolding(self::MANAGER);
        $legacy = self::legacy();
        $this->scriptForm($legacy);
        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertSame('number', self::element($html, '#hardwareSettinglockPin')->getAttribute('type'));
        $this->assertSame('5', self::element($html, '#hardwareSettinglockPin')->getAttribute('value'));
        $this->assertStringContainsString('a wrong pin can hold a door open', $html, 'Each setting carries its words from the catalogue.');
        $this->assertStringContainsString('4 to 9 or 14 to 19', $html);
        $this->assertSame('SELECT', self::element($html, '#hardwareSettinglockOnLevel')->tagName);
        $this->assertSame(HardwareWords::SETTINGS_SENT, trim(self::element($html, '[data-testid="hardwareSettingsSent"]')->textContent ?? ''), 'The card says how a piece whose key is sent takes its settings.');
        $fields = self::fieldsOf($html);
        $this->patch(self::page(), $fields)->assertRedirect(self::page());
        $this->assertSame([], $this->changes(), 'Settings left as drawn are not sent.');

        $this->api->respond('PUT', '/api/v1/hardware/'.A::id('front').'/settings', 200, $legacy);
        $fields['settings']['lockPin'] = '6';
        $fields['settings']['exitButtonPin'] = '';
        $this->patch(self::page(), $fields)->assertRedirect(self::page());

        $this->assertSame(['PUT /api/v1/hardware/'.A::id('front').'/settings'], $this->changes());
        $sent = $this->api->callsTo('PUT', '/api/v1/hardware/'.A::id('front').'/settings')[0]['body'];
        $this->assertIsArray($sent);
        $this->assertSame(['lockPin' => 6, 'lockOnLevel' => 'high', 'greenLedPin' => null, 'greenLedOnLevel' => 'low', 'redLedPin' => null, 'redLedOnLevel' => 'low', 'exitButtonPin' => null, 'openSeconds' => 5], (array) ($sent['settings'] ?? null), 'Every setting goes whole, a number as a number and an empty field as null.');
    }

    public function test_a_secret_is_drawn_empty_with_whether_it_is_set_and_sent_only_where_typed_and_a_hardware_setting_offers_the_hardware_that_holds_a_lock(): void
    {
        $this->signInHolding(self::MANAGER);
        $camera = self::camera();
        $this->scriptForm($camera);
        $door = ['id' => A::id('back'), 'name' => 'Back door reader', 'location' => ['type' => 'area', 'id' => A::id('yard'), 'etag' => '"r11f6443dd60a5f9d39b4101c1013c907"', 'name' => 'Yard']] + self::piece();
        $display = ['id' => A::id('wall'), 'name' => 'Lobby display', 'type' => 'wallDisplay', 'cannotUnlockReason' => 'noLatch'] + self::piece();
        $offline = ['id' => A::id('side'), 'name' => 'Side door reader', 'location' => null, 'cannotUnlockReason' => 'noLocation'] + self::piece();
        $otherCamera = ['id' => A::id('cam2'), 'name' => 'Back camera', 'type' => 'cameraBarcodeReader', 'cannotUnlockReason' => 'noLatch'] + self::piece();
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$door, $display, $offline, $camera, $otherCamera]));
        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertSame('password', self::element($html, '#hardwareSettingpassword')->getAttribute('type'));
        $this->assertSame('', (string) self::element($html, '#hardwareSettingpassword')->getAttribute('value'), 'A secret is never drawn back.');
        $this->assertSame('Set', trim(self::element($html, '[data-testid="hardwareSettingpasswordSet"]')->textContent ?? ''));
        $door = self::element($html, '#hardwareSettingdoor');
        $this->assertSame('SELECT', $door->tagName);
        $offered = array_map(static fn (Element $option): string => $option->getAttribute('value') ?? '', iterator_to_array($door->querySelectorAll('option')));
        $this->assertSame(['', A::id('side'), A::id('back')], $offered, 'It offers None and the other hardware whose type holds a latch: neither the wall display, another camera, nor the camera itself.');
        $this->assertSame(A::id('back'), $door->querySelector('option[selected]')?->getAttribute('value'));
        $side = $door->querySelector('option[value="'.A::id('side').'"]');
        $this->assertTrue((bool) $side?->hasAttribute('disabled'), 'A piece that cannot be unlocked now is drawn disabled.');
        $this->assertSame('Side door reader: No location', trim($side->textContent ?? ''));
        $this->assertSame('Any RTSP camera', trim(self::element($html, '#hardwareSettingcameraType option[selected]')->textContent ?? ''), 'A choice is drawn by its own words.');

        $fields = self::fieldsOf($html);
        $this->patch(self::page(), $fields)->assertRedirect(self::page());
        $this->assertSame([], $this->changes(), 'A secret left empty and nothing else changed sends nothing.');

        $this->api->respond('PUT', '/api/v1/hardware/'.A::id('front').'/settings', 200, $camera);
        $fields['settings']['address'] = '192.0.2.21';
        $this->patch(self::page(), $fields)->assertRedirect(self::page());
        $sent = (array) ($this->api->callsTo('PUT', '/api/v1/hardware/'.A::id('front').'/settings')[0]['body']['settings'] ?? null);
        $this->assertArrayNotHasKey('password', $sent, 'A secret left empty is left out, so the server keeps it.');
        $this->assertSame(A::id('back'), $sent['door'] ?? null);

        $fields['settings']['password'] = 'new secret';
        $this->patch(self::page(), $fields)->assertRedirect(self::page());
        $sent = (array) ($this->api->callsTo('PUT', '/api/v1/hardware/'.A::id('front').'/settings')[1]['body']['settings'] ?? null);
        $this->assertSame('new secret', $sent['password'] ?? null, 'A secret typed is sent as typed.');
    }

    public function test_a_setting_used_with_another_settings_choice_is_drawn_disabled_with_its_words_until_that_choice_and_is_left_out_while_disabled(): void
    {
        $this->signInHolding(self::MANAGER);
        $camera = self::camera();
        $this->scriptForm($camera);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([]));
        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $quickReply = self::element($html, '[data-testid="hardwareSettingUsedallowedQuickReply"]');
        $this->assertFalse($quickReply->hasAttribute('disabled'), 'Used where the governing choice is the one it names.');
        $this->assertSame('settings[allowedSays]:quickReply', $quickReply->getAttribute('data-mh-enabled-when'), 'The kit\'s script enables it as the select changes.');
        $speech = self::element($html, '[data-testid="hardwareSettingUsedallowedSpeech"]');
        $this->assertTrue($speech->hasAttribute('disabled'), 'Drawn disabled while the governing select holds another choice.');
        $this->assertStringContainsString('Used only when "When someone is let in, the camera" is set to "Speaks words".', $speech->textContent ?? '');
        $this->assertStringContainsString('Used only when "When someone is turned away, the camera" is set to "Plays a quick reply".', self::element($html, '[data-testid="hardwareSettingUsedrefusedQuickReply"]')->textContent ?? '');

        $fields = self::fieldsOf($html);
        $fields['settings']['address'] = '192.0.2.21';
        $this->api->respond('PUT', '/api/v1/hardware/'.A::id('front').'/settings', 200, $camera);
        $this->patch(self::page(), $fields)->assertRedirect(self::page());
        $sent = (array) ($this->api->callsTo('PUT', '/api/v1/hardware/'.A::id('front').'/settings')[0]['body']['settings'] ?? null);
        $this->assertSame(3, $sent['allowedQuickReply'] ?? null);
        $this->assertArrayNotHasKey('allowedSpeech', $sent, 'A field the browser does not send, being disabled, is left out, and the server takes its default.');
    }

    public function test_a_refused_save_puts_back_what_was_typed_but_a_secret(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::camera());
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([]));
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->api->respond('PUT', '/api/v1/hardware/'.A::id('front').'/settings', 400, A::refusal('invalidArgument', 'Enter the camera\'s address.', ['settings.address' => 'Enter the camera\'s address.']));
        $fields['settings']['address'] = 'not an address!';
        $fields['settings']['password'] = 'typed secret';

        $this->patch(self::page(), $fields)->assertRedirect(self::page());

        $old = $this->app->make(Session::class)->get('_old_input');
        $this->assertIsArray($old);
        $this->assertSame('not an address!', $old['settings']['address'] ?? null, 'What was typed is put back.');
        $this->assertArrayNotHasKey('password', (array) ($old['settings'] ?? []), 'A secret typed is never put back.');
    }

    public function test_without_the_permission_to_manage_hardware_the_settings_are_drawn_disabled(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.tool.view', 'access.area.view']);
        $this->scriptForm(self::legacy());
        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertNotNull(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('fieldset[disabled][data-testid="hardwareSettingsGroup"]'), 'The settings are drawn, and cannot be changed.');
        $this->assertStringContainsString(NoPermission::WORDS, InPlace::part($html, 'hardwareDetails'));
    }

    public function test_the_lists_row_leads_to_the_page_carrying_the_lists_address_and_holds_no_act_and_the_old_edit_is_gone(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([self::piece()]));

        $page = $this->get('/admin/hardware')->assertOk();

        $list = app(ListRegistry::class)->named(HardwareList::ROUTE, HardwareList::OPERATION);
        $this->assertSame(['listHardware', HardwareList::class, [ListFilter::RETIRED], null], [$list->operation, $list->neighbors, $list->filterFields(), $list->search]);
        $page->assertSee('<a href="'.self::page().'?'.ListUrl::FIELD.'='.rawurlencode('/admin/hardware').'" data-testid="hardwareName">Front door</a>', false);
        foreach (['editHardware', 'setUpHardware', 'retireHardware', 'moveHardware', 'setCredentialTypes', 'editScreen'] as $gone) {
            $page->assertDontSee('data-testid="'.$gone.'"', false);
        }
        foreach (['/edit', '/location', '/credentialTypes', '/screen'] as $path) {
            $this->get(self::page().$path)->assertNotFound();
        }
        foreach (['/location', '/credentialTypes', '/screen'] as $path) {
            $this->assertContains($this->put(self::page().$path, ['etag' => self::TAG])->getStatusCode(), [404, 405], 'No form is taken at '.$path.'.');
        }
        $this->assertSame([], $this->changes());
    }

    public function test_a_piece_opened_from_the_list_steps_through_it_with_the_neighbors_read_once_the_piece_is_given(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $this->api->respond('GET', '/api/v1/hardware/'.A::id('front').'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('annex'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Annex reader'],
            'next' => ['id' => A::id('mill'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Mill'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/hardware');

        $html = (string) $this->get(self::page().'?'.$kept)->assertOk()->getContent();

        $head = InPlace::part($html, ShowHardware::HEAD);
        $this->assertStringContainsString('href="/admin/hardware" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/hardware/'.A::id('annex')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/hardware/'.A::id('mill')).'?'.$kept.'" rel="next"', $head);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/hardware/'.A::id('front').'/neighbors')[0]['query'], 'The list draws no filter, so none is sent.');
        $this->assertStringContainsString('action="'.self::page().'?'.$kept.'"', $html, 'The form keeps where the page was opened from.');
        $this->assertStringContainsString(self::page().'?'.$kept, $head, 'So does each act in More.');
    }

    public function test_only_the_name_changed_sends_change_hardware_alone_with_no_reauthentication_and_comes_back_to_the_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->api->respond('PATCH', '/api/v1/hardware/'.A::id('front'), 200, ['etag' => self::TAG_ONE, 'name' => 'Front gate'] + self::piece());

        $this->call('PATCH', self::page(), ['name' => 'Front gate'] + $fields, [], [], InPlace::pressed(ShowHardware::DETAILS, self::page()))->assertNoContent();

        $this->assertSame(['PATCH /api/v1/hardware/'.A::id('front')], $this->changes(), 'Nothing but the name is sent, and no reauthentication is begun.');
        $sent = $this->api->callsTo('PATCH', '/api/v1/hardware/'.A::id('front'))[0];
        $this->assertSame(['name' => 'Front gate'], $sent['body']);
        $this->assertSame(self::TAG, $sent['headers']['If-Match'] ?? null);
        $this->assertSame('Hardware saved', session(AdminFeedback::DONE));
    }

    public function test_a_form_sent_as_it_was_drawn_calls_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());

        $this->patch(self::page(), ['credentialTypes' => ['sessionPass', 'badge']] + $fields)->assertRedirect(self::page())->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');

        $this->assertSame([], $this->changes(), 'The same types in another order are no change.');
    }

    public function test_every_group_changed_goes_location_reads_name_screen_each_with_the_tag_the_one_before_answered(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $id = A::id('front');
        $this->api->respond('PUT', '/api/v1/hardware/'.$id.'/location', 200, ['etag' => self::TAG_ONE] + self::piece());
        $this->api->respond('PUT', '/api/v1/hardware/'.$id.'/credentialTypes', 200, ['etag' => self::TAG_TWO] + self::piece());
        $this->api->respond('PATCH', '/api/v1/hardware/'.$id, 200, ['etag' => self::TAG_THREE, 'name' => 'Laser reader'] + self::piece());
        $this->api->respond('PUT', '/api/v1/hardware/'.$id.'/screen', 200, self::piece());

        $this->patch(self::page(), [
            'name' => 'Laser reader', 'location' => 'tool:'.A::id('laser'), 'credentialTypes' => ['accessCard'],
            'layout' => 'welcome', 'lineName0' => 'heading', 'lineText0' => 'Scan here', 'lineName1' => 'note', 'lineText1' => 'Lasers only',
        ] + $fields)->assertRedirect(self::page())->assertSessionHas(AdminFeedback::DONE, 'Hardware saved');

        $this->assertSame(['PUT /api/v1/hardware/'.$id.'/location', 'PUT /api/v1/hardware/'.$id.'/credentialTypes', 'PATCH /api/v1/hardware/'.$id, 'PUT /api/v1/hardware/'.$id.'/screen'], $this->changes());
        $calls = [
            $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/location')[0],
            $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/credentialTypes')[0],
            $this->api->callsTo('PATCH', '/api/v1/hardware/'.$id)[0],
            $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/screen')[0],
        ];
        $this->assertSame([self::TAG, self::TAG_ONE, self::TAG_TWO, self::TAG_THREE], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $calls));
        $this->assertSame([
            ['type' => 'tool', 'id' => A::id('laser')],
            ['credentialTypes' => ['accessCard']],
            ['name' => 'Laser reader'],
            ['layout' => 'welcome', 'values' => ['heading' => 'Scan here', 'note' => 'Lasers only']],
        ], array_column($calls, 'body'));
    }

    public function test_a_location_changed_asks_the_reauthentication_before_anything_is_saved_and_none_moves_it_nowhere(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $id = A::id('front');
        $this->api->respond('PATCH', '/api/v1/hardware/'.$id, 200, ['etag' => self::TAG_TWO, 'name' => 'Old door'] + self::piece());

        $this->sendThroughReauthentication('DELETE', '/api/v1/hardware/'.$id.'/location', 200, ['etag' => self::TAG_ONE, 'location' => null] + self::piece(), self::page(), 'PATCH', '/admin/hardware/'.$id,
            ['name' => 'Old door', 'location' => ''] + $fields, 'clearHardwareLocation', ['hardwareId' => $id])->assertRedirect(self::page());

        $this->assertSame(['DELETE /api/v1/hardware/'.$id.'/location', 'DELETE /api/v1/hardware/'.$id.'/location', 'PATCH /api/v1/hardware/'.$id], $this->changes(), 'The name is sent only once the person confirmed it is them.');
        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PATCH', '/api/v1/hardware/'.$id)[0]['headers']['If-Match'] ?? null);
    }

    public function test_reads_changed_asks_the_reauthentication_and_sends_the_types_ticked_whole(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $id = A::id('front');

        $this->sendThroughReauthentication('PUT', '/api/v1/hardware/'.$id.'/credentialTypes', 200, ['credentialTypes' => ['badge', 'accessCard']] + self::piece(), self::page(), 'PATCH', '/admin/hardware/'.$id,
            ['credentialTypes' => ['accessCard', 'badge']] + $fields, 'setHardwareCredentialTypes', ['hardwareId' => $id])->assertRedirect(self::page());

        $this->assertSame(['credentialTypes' => ['badge', 'accessCard']], $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/credentialTypes')[1]['body'], 'Sent whole, in the order of the list.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/location'));
    }

    public function test_a_later_call_refused_after_an_earlier_one_saved_says_the_other_changes_were_saved_and_keeps_what_was_typed(): void
    {
        $this->signInHolding(self::MANAGER);
        $words = 'Give a shorter name.';
        $id = A::id('front');
        $moved = ['etag' => self::TAG_ONE, 'location' => ['type' => 'tool', 'id' => A::id('laser'), 'etag' => '"rcbb6527118201ee9c502da65cfe2f546"', 'name' => 'Laser engraver']] + self::piece();
        $this->api->respond('GET', '/api/v1/hardware/'.$id, 200, self::piece());
        $this->scriptForm($moved);
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->api->respond('PUT', '/api/v1/hardware/'.$id.'/location', 200, $moved);
        $this->api->respond('PATCH', '/api/v1/hardware/'.$id, 400, A::refusal('invalidArgument', $words, ['name' => $words]));
        $this->api->respond('PATCH', '/api/v1/hardware/'.$id, 200, ['name' => 'Laser door'] + $moved);

        $this->patch(self::page(), ['name' => 'A name far too long', 'location' => 'tool:'.A::id('laser')] + $fields)->assertRedirect(self::page());

        $page = $this->get(self::page())->assertOk();
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="othersSaved">'.SeveralCallSave::OTHERS_SAVED.'</div>', 'value="A name far too long"', $words], false);
        $page->assertSee('class="form-control is-invalid" id="hardwareEditName"', false);
        $this->assertStringContainsString('name="etag" value="'.e(self::TAG_ONE).'"', $html, 'The tag is the piece\'s as it now stands.');
        $this->assertStringContainsString('name="'.ChangeHardware::DRAWN_LOCATION.'" value="tool:'.A::id('laser').'"', $html, 'What it was drawn with is the piece as it now stands.');

        $before = count($this->changes());
        $this->patch(self::page(), ['name' => 'Laser door'] + self::fieldsOf($html))->assertSessionHas(AdminFeedback::DONE, 'Hardware saved');

        $this->assertSame(['PATCH /api/v1/hardware/'.$id], array_slice($this->changes(), $before), 'A second press sends only what still differs.');
        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PATCH', '/api/v1/hardware/'.$id)[1]['headers']['If-Match'] ?? null);
    }

    public function test_a_type_this_page_does_not_know_draws_reads_disabled_and_a_save_keeps_it(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respondWithAValueAdded('GET', '/api/v1/hardware/'.A::id('front'), 200, ['credentialTypes' => ['badge', 'palmScan']] + self::piece());
        $this->scriptTreeOfPlaces();
        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $fields = self::fieldsOf($html);
        $this->api->respond('PATCH', '/api/v1/hardware/'.A::id('front'), 200, ['etag' => self::TAG_ONE, 'name' => 'Front gate'] + self::piece());

        $this->patch(self::page(), ['name' => 'Front gate', 'credentialTypes' => ['accessCard']] + $fields)->assertRedirect(self::page());

        $reads = self::element($html, 'fieldset[data-testid="hardwareReadsGroup"]');
        $this->assertTrue($reads->hasAttribute('disabled'));
        $this->assertStringContainsString(HardwareWords::UNKNOWN_READS, (string) $reads->textContent);
        $this->assertSame(['PATCH /api/v1/hardware/'.A::id('front')], $this->changes(), 'What it reads is never sent, so the type the page does not know is kept.');
    }

    public function test_a_location_the_choices_do_not_hold_stays_chosen_and_a_name_alone_sends_no_location(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::inTheYard());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->api->respond('PATCH', '/api/v1/hardware/'.A::id('front'), 200, ['etag' => self::TAG_ONE, 'name' => 'Yard gate'] + self::inTheYard());

        $this->patch(self::page(), ['name' => 'Yard gate'] + $fields)->assertRedirect(self::page());

        $this->assertSame('area:'.A::id('yard'), $fields['location']);
        $this->assertSame(['PATCH /api/v1/hardware/'.A::id('front')], $this->changes());
    }

    public function test_none_chosen_over_a_location_the_choices_do_not_hold_is_kept_chosen_after_a_refusal(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('front');
        $this->scriptForm(self::inTheYard());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->scriptForm(self::inTheYard());
        $this->api->respond('DELETE', '/api/v1/hardware/'.$id.'/location', 400, A::refusal('invalidArgument', 'Choose where it is.', ['id' => 'Choose where it is.', 'etag' => '"rdf45f40e4ea356fa8aff56debc09d225"']));

        $this->patch(self::page(), ['location' => ''] + $fields)->assertRedirect(self::page());

        $again = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->assertSame('', $again['location'], 'None, as chosen, is drawn chosen, never the place it is now.');
    }

    public function test_after_a_refusal_with_nothing_saved_a_second_press_goes_with_the_first_tag(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('front');
        $words = 'Give a shorter name.';
        $this->scriptForm(self::piece());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->scriptForm(['etag' => self::TAG_THREE, 'credentialTypes' => ['accessCard']] + self::piece());
        $this->api->respond('PATCH', '/api/v1/hardware/'.$id, 400, A::refusal('invalidArgument', $words, ['name' => $words]));
        $this->api->respond('PATCH', '/api/v1/hardware/'.$id, 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));

        $this->patch(self::page(), ['name' => 'A name far too long'] + $fields)->assertRedirect(self::page());
        $again = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $this->patch(self::page(), ['name' => 'Gate'] + $again)->assertRedirect(self::page());

        $this->assertSame(self::TAG, $again['etag'], 'The form goes on carrying the tag it was sent with.');
        $this->assertSame(['PATCH /api/v1/hardware/'.$id, 'PATCH /api/v1/hardware/'.$id], $this->changes());
        $this->assertSame([self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('PATCH', '/api/v1/hardware/'.$id)),
            'The second press goes with the first tag, so the server refuses it over the change made meanwhile.');
    }

    public function test_location_and_reads_changed_together_ask_one_dialog_and_each_goes_once_after_it(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $id = A::id('front');
        $this->api->respond('PUT', '/api/v1/hardware/'.$id.'/credentialTypes', 200, ['etag' => self::TAG_TWO] + self::piece());

        $this->sendThroughReauthentication('PUT', '/api/v1/hardware/'.$id.'/location', 200, ['etag' => self::TAG_ONE] + self::piece(), self::page(), 'PATCH', '/admin/hardware/'.$id,
            ['location' => 'tool:'.A::id('laser'), 'credentialTypes' => ['accessCard']] + $fields, 'setHardwareLocation', ['hardwareId' => $id])->assertRedirect(self::page());

        $this->assertSame(['PUT /api/v1/hardware/'.$id.'/location', 'PUT /api/v1/hardware/'.$id.'/location', 'PUT /api/v1/hardware/'.$id.'/credentialTypes'], $this->changes(),
            'Reads waits for the dialog and goes once, after the location.');
        $this->assertSame(self::TAG_ONE, $this->api->callsTo('PUT', '/api/v1/hardware/'.$id.'/credentialTypes')[0]['headers']['If-Match'] ?? null);
    }

    public function test_after_the_dialog_the_save_comes_back_to_the_page_with_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $id = A::id('front');
        $from = '/admin/places/'.A::id('area');
        $opened = self::page().'?'.http_build_query(['from' => $from]);
        $fields = self::fieldsOf((string) $this->get($opened)->assertOk()->getContent());
        $this->assertSame($from, $fields['from'] ?? null, 'The form carries where the page was opened from among its fields.');

        $this->sendThroughReauthentication('PUT', '/api/v1/hardware/'.$id.'/credentialTypes', 200, ['credentialTypes' => ['badge', 'accessCard']] + self::piece(), $opened, 'PATCH', '/admin/hardware/'.$id,
            ['credentialTypes' => ['accessCard', 'badge']] + $fields, 'setHardwareCredentialTypes', ['hardwareId' => $id])->assertRedirect($opened);
    }

    public function test_the_dialog_cancelled_comes_back_to_the_page_with_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $id = A::id('front');
        $opened = self::page().'?'.http_build_query(['from' => '/admin/places/'.A::id('area')]);
        $fields = self::fieldsOf((string) $this->get($opened)->assertOk()->getContent());
        $this->api->respond('PUT', '/api/v1/hardware/'.$id.'/credentialTypes', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->from($opened)->patch('/admin/hardware/'.$id, ['credentialTypes' => ['accessCard']] + $fields)->assertRedirect($opened);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->get('/confirm/cancel?state='.urlencode($dialog['state']))->assertRedirect($opened);
    }

    public function test_a_dialog_cancelled_sends_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptForm(self::piece());
        $fields = self::fieldsOf((string) $this->get(self::page())->assertOk()->getContent());
        $id = A::id('front');
        $this->api->respond('PUT', '/api/v1/hardware/'.$id.'/credentialTypes', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $this->from(self::page())->patch(self::page(), ['name' => 'Gate', 'credentialTypes' => ['accessCard']] + $fields)->assertRedirect(self::page());
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->get('/confirm/cancel?state='.urlencode($dialog['state']))->assertRedirect(self::page());

        $this->assertSame(['PUT /api/v1/hardware/'.$id.'/credentialTypes'], $this->changes(), 'Nothing is sent but the call refused, and the name never.');
        $this->assertEmpty(session(Reauthentications::SESSION_KEY), 'Nothing waits.');
    }

    public function test_without_the_permission_to_manage_hardware_save_every_group_and_the_acts_are_drawn_disabled_and_nothing_is_sent(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.tool.view', 'access.area.view']);
        $this->api->respond('GET', '/api/v1/hardware/'.A::id('front'), 200, self::piece());

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, ShowHardware::HEAD), 'save');
        InPlace::assertDisabledIn(InPlace::part($html, ShowHardware::HEAD), 'retireHardware');

        foreach (['hardwareNameGroup', 'hardwareLocationGroup', 'hardwareReadsGroup', 'hardwareScreenGroup'] as $group) {
            $fieldset = self::element($html, '[data-testid="'.$group.'"]');
            $this->assertTrue($fieldset->hasAttribute('disabled'), $group.' is disabled.');
            $this->assertStringContainsString(NoPermission::WORDS, (string) $fieldset->textContent, $group.' says why.');
        }
        $this->assertSame('Wood shop', trim((string) self::element($html, '[data-testid="hardwareEditLocationWords"]')->textContent), 'The place is said in words, and the lists are not read.');

        $this->patch(self::page(), ['name' => 'Front gate', 'location' => '', 'credentialTypes' => ['accessCard'], 'layout' => 'other'] + self::fieldsOf($html))
            ->assertRedirect(self::page())->assertSessionHas('admin.refusal.message', NoPermission::WORDS);
        $this->assertSame([], $this->changes(), 'What is posted anyway is answered as its disabled controls, and nothing is sent.');
    }

    public function test_without_the_permissions_to_see_tools_and_areas_location_alone_is_disabled_and_carried_unchanged(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.installRelease', 'access.hardwareRelease.delete']);
        $this->api->respond('GET', '/api/v1/hardware/'.A::id('front'), 200, self::piece());
        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertTrue(self::element($html, '[data-testid="hardwareLocationGroup"]')->hasAttribute('disabled'));
        $this->assertFalse(self::element($html, '[data-testid="hardwareNameGroup"]')->hasAttribute('disabled'));
        $this->api->respond('PATCH', '/api/v1/hardware/'.A::id('front'), 200, ['name' => 'Front gate'] + self::piece());

        $this->patch(self::page(), ['name' => 'Front gate'] + self::fieldsOf($html))->assertRedirect(self::page());

        $this->assertSame(['PATCH /api/v1/hardware/'.A::id('front')], $this->changes());
    }

    /**
     * Script the reads the form makes: the piece, then the tools and the areas it chooses among, a spare saw
     * and a laser cutter in a wood shop inside the main building.
     *
     * @param  array<string, mixed>  $piece  The piece as readHardware answers it.
     */
    private function scriptForm(array $piece): void
    {
        $this->api->respond('GET', '/api/v1/hardware/'.A::id('front'), 200, $piece);
        $this->scriptTreeOfPlaces();
    }

    /**
     * Script the tools and the areas the form chooses among, a spare saw and a laser cutter in a wood shop
     * inside the main building.
     */
    private function scriptTreeOfPlaces(): void
    {
        $this->api->respond('GET', '/api/v1/tools', 200, A::list([PlaceScreensTest::tool('spare', 'Spare saw'), PlaceScreensTest::tool('laser', 'Laser engraver', ['id' => A::id('wood'), 'etag' => '"r11f6443dd60a5f9d39b4101c1013c907"', 'name' => 'Wood shop'])]));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop', parent: 'main'), PlaceScreensTest::area('main', 'Main building')]));
    }

    /**
     * A reader in the wood shop as the API answers it, reading badges and session passes and showing a welcome.
     *
     * @return array<string, mixed>
     */
    private static function piece(): array
    {
        return [
            'id' => A::id('front'), 'etag' => self::TAG, 'name' => 'Front door', 'createdAt' => PlaceScreensTest::moment(), 'type' => 'reader', 'credentialTypes' => ['badge', 'sessionPass'],
            'location' => ['type' => 'area', 'id' => A::id('wood'), 'etag' => '"r11f6443dd60a5f9d39b4101c1013c907"', 'name' => 'Wood shop'], 'area' => null,
            'inService' => true, 'outOfServiceReason' => null, 'state' => 'online', 'lastSeenAt' => null, 'software' => null, 'release' => null, 'releaseNotTaken' => null, 'faults' => [], 'showing' => null, 'faultsReportedAt' => null,
            'screen' => ['layout' => 'welcome', 'values' => ['heading' => 'Hello'], 'url' => null], 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'unlock' => null, 'unlockedFor' => null, 'cannotUnlockReason' => null, 'settings' => new \stdClass, 'webhookSubscription' => null, 'key' => null, 'addedBy' => null,
        ];
    }

    /**
     * A legacy reader, its lock on pin 5 and every other setting as it starts (HW-17).
     *
     * @return array<string, mixed>
     */
    private static function legacy(): array
    {
        $settings = (object) ['lockPin' => 5, 'lockOnLevel' => 'high', 'greenLedPin' => null, 'greenLedOnLevel' => 'low', 'redLedPin' => null, 'redLedOnLevel' => 'low', 'exitButtonPin' => null, 'openSeconds' => 5];

        return ['type' => 'legacyReader', 'credentialTypes' => ['accessCard'], 'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => null], 'settings' => $settings] + self::piece();
    }

    /**
     * A camera barcode reader, its password set and its door the back door's reader (HW-17, HW-18).
     *
     * @return array<string, mixed>
     */
    private static function camera(): array
    {
        $settings = (object) ['cameraType' => 'rtsp', 'address' => '192.0.2.20', 'user' => 'admin', 'password' => true, 'streamPath' => null, 'framesPerSecond' => 4, 'decodeFrames' => 'all', 'door' => A::id('back'), 'openSeconds' => 10,
            'allowedSays' => 'quickReply', 'allowedQuickReply' => 3, 'allowedSpeech' => null, 'refusedSays' => 'nothing', 'refusedQuickReply' => null, 'refusedSpeech' => null];

        return ['type' => 'cameraBarcodeReader', 'credentialTypes' => ['badge', 'sessionPass'], 'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => null], 'settings' => $settings] + self::piece();
    }

    /**
     * The reader, at an area the choices do not hold.
     *
     * @return array<string, mixed>
     */
    private static function inTheYard(): array
    {
        return ['location' => ['type' => 'area', 'id' => A::id('yard'), 'etag' => '"r11f6443dd60a5f9d39b4101c1013c907"', 'name' => 'Yard']] + self::piece();
    }

    /**
     * The address the page's form is sent to: the page itself.
     */
    private static function page(): string
    {
        return 'http://localhost/admin/hardware/'.A::id('front');
    }

    /**
     * What the Edit sends as it is drawn: every field it holds that is not disabled, a box only where ticked,
     * a select's chosen option, read from the page as the browser reads it; the test sends its own method.
     *
     * @param  string  $html  The page.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="hardwareEditForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null || $type === 'submit'
                || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => (string) $field->textContent,
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);
        unset($fields['_token'], $fields['_method']);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form, but the forgery token and the method. */
        return $fields;
    }

    /**
     * The one element of a page that a selector finds.
     *
     * @param  string  $html  The page.
     * @param  string  $selector  The selector.
     */
    private static function element(string $html, string $selector): Element
    {
        $element = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector($selector);
        self::assertNotNull($element, 'The page draws '.$selector.'.');

        return $element;
    }

    /**
     * The calls that change something, in the order they were sent.
     *
     * @return list<string>
     */
    private function changes(): array
    {
        return array_values(array_map(static fn (array $call): string => $call['method'].' '.$call['path'],
            array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET' && ! str_contains($call['path'], 'Reauthentications'))));
    }
}
