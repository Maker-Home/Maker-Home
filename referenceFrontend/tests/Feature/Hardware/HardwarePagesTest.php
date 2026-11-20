<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Hardware\WhosHereScreen;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\PresenceWords;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\RoutedApiTransport;
use Tests\TestCase;

/**
 * The pages of a browser that is hardware (docs/design.md HW-4, HW-10, HW-13, HW-7), with the client
 * faked: the set-up page puts what was typed into the code's one form before it calls, draws a refusal
 * beside the field with the field empty, and says which hardware an already set-up browser is; the
 * hardware's page goes to the set-up page with no key, draws the who's-here screen for that type and a
 * line for a type with no screen; the screen draws the names the server answered in its order, the count
 * of the rows, every page read, the empty roster, the reading again at half the server's pace, and a read
 * that fails, which redraws the line alone.
 */
final class HardwarePagesTest extends TestCase
{
    /** The hardware's key, as the session keeps it. */
    private const string KEY = 'mhk_theScreensOwnKeyNeverShown0123456789';

    /** The API, scripted by route. */
    private RoutedApiTransport $api;

    /** The moment the test runs at. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(14, 5);
        $this->travelTo($this->now);
        $this->api = new RoutedApiTransport;
        $this->api->fallback('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->app->instance(ApiTransport::class, $this->api);
    }

    public function test_the_code_is_put_into_its_one_form_before_it_is_handed_in(): void
    {
        foreach (['ab2c 3def-4ghj' => 'mhs_AB2C3DEF4GHJ', ' MHS_ab2c-3def-4ghj ' => 'mhs_AB2C3DEF4GHJ', 'mhs_AB2C3DEF4GHJ' => 'mhs_AB2C3DEF4GHJ'] as $typed => $sent) {
            $this->api->forgetAnswers();
            $this->api->answer('POST', '/api/v1/hardwareKeys', 201, self::handedOut(self::KEY));

            $this->post('/hardware/setUp', ['code' => $typed])->assertRedirect('/hardware');

            $last = array_last($this->api->callsTo('POST', '/api/v1/hardwareKeys'));
            $this->assertNotNull($last);
            $this->assertSame(['code' => $sent], $last['body'], "{$typed} is handed in as {$sent}.");
            $this->assertArrayNotHasKey('Idempotency-Key', $last['headers'], 'The operation takes no idempotency key.');
        }
    }

    public function test_a_refused_code_is_drawn_beside_the_field_and_the_field_keeps_nothing_typed(): void
    {
        $this->api->answer('POST', '/api/v1/hardwareKeys', 404, A::refusal('notFound', 'That set-up code is not one we know, or it has ended. Ask for a new one on the Hardware page.'));

        $this->post('/hardware/setUp', ['code' => 'ab2c3def4ghj'])->assertRedirect('/hardware/setUp');
        $page = $this->get('/hardware/setUp')->assertOk();

        $page->assertSeeInOrder([PresenceWords::SET_UP_TITLE, 'That set-up code is not one we know, or it has ended.', PresenceWords::CODE_LABEL, PresenceWords::CODE_HINT, PresenceWords::SET_UP]);
        $page->assertSee('name="code"', false)->assertSee('value=""', false)->assertDontSee('ab2c3def4ghj')->assertDontSee('AB2C3DEF4GHJ');
        $page->assertSee('data-mh-page', false)->assertDontSee('data-mh-menu', false);
        $this->assertNull(session(HardwareKeys::SESSION), 'Nothing is kept.');
        $this->assertStringNotContainsString('AB2C3DEF4GHJ', (string) json_encode($this->app->make('session.store')->all()), 'The code is not put back.');
    }

    public function test_a_browser_already_set_up_says_as_which_hardware_and_draws_no_form(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);

        $page = $this->get('/hardware/setUp')->assertOk();

        $page->assertSee('This browser is already set up as Front screen.');
        $page->assertSee('href="'.route('hardware.show').'"', false)->assertDontSee('name="code"', false);
        $page->assertDontSee(self::KEY);
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'The page asks the API nothing of its own.');
    }

    public function test_the_hardwares_page_with_no_key_goes_to_the_set_up_page(): void
    {
        $this->get('/hardware')->assertRedirect('/hardware/setUp');

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_a_type_with_no_screen_says_which_hardware_the_browser_is_and_that_there_is_nothing_to_show(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(['type' => 'reader', 'name' => 'Side door']));

        $page = $this->get('/hardware')->assertOk();

        $page->assertSee('This browser is set up as Side door. There is nothing to show here.');
        $page->assertDontSee(PresenceWords::TITLE);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/presences'));
    }

    public function test_the_screen_draws_every_name_the_server_answered_in_its_order_with_the_count_and_nothing_else_of_a_person(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current());
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([self::presence('Robin T.', 'personRobin'), self::presence('Sam K.'), self::presence('Alex P.')]));

        $page = $this->get('/hardware')->assertOk();

        self::assertScreen($page);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'), 'A page of names is never stored.');
        $page->assertSeeInOrder([PresenceWords::TITLE, '3 in the building', 'Robin T.', 'Sam K.', 'Alex P.', 'Updated', '14:05']);
        $roster = InPlace::part((string) $page->getContent(), WhosHereScreen::ROSTER);
        $this->assertStringNotContainsString('<a ', $roster, 'No name links anywhere, even where the server answered an id.');
        $this->assertStringNotContainsString('Main building', (string) $page->getContent(), 'No area is drawn.');
        $this->assertStringNotContainsString('13:', (string) $page->getContent(), 'No time of a scan is drawn.');
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/presences')[0]['query']);
    }

    public function test_one_person_is_counted_as_one_and_an_empty_roster_says_nobody_is_in(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current());
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([self::presence('Robin T.')]));
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([]));

        $this->get('/hardware')->assertOk()->assertSee('1 in the building');
        $empty = $this->get('/hardware')->assertOk();

        $empty->assertSee(PresenceWords::NOBODY)->assertDontSee('in the building</p>', false)->assertDontSee('data-testid="presenceName"', false);
    }

    public function test_every_page_of_the_roster_is_read(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current());
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([self::presence('Robin T.')], 'cursorOfThePageAfter'));
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([self::presence('Sam K.')]));

        $page = $this->get('/hardware')->assertOk();

        $page->assertSeeInOrder(['2 in the building', 'Robin T.', 'Sam K.']);
        $calls = $this->api->callsTo('GET', '/api/v1/presences');
        $this->assertCount(2, $calls);
        $this->assertSame(['cursor' => 'cursorOfThePageAfter', 'limit' => '200'], $calls[1]['query']);
    }

    public function test_the_screen_reads_itself_again_at_half_the_pace_the_server_answers(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, ['heartbeatIntervalSeconds' => 40] + self::current());
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([self::presence('Robin T.')]));

        $html = (string) $this->get('/hardware')->assertOk()->getContent();

        $status = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById(WhosHereScreen::STATUS);
        $this->assertNotNull($status);
        $this->assertSame('20', $status->getAttribute('data-mh-read-again'));
        $this->assertSame(WhosHereScreen::ROSTER.' '.WhosHereScreen::TIME, $status->getAttribute('data-mh-target'));
        $this->assertSame(['pace' => 40], array_intersect_key((array) session(HardwareKeys::SESSION), ['pace' => true]), 'The pace is kept beside the key.');
    }

    public function test_a_read_again_redraws_the_roster_the_line_and_the_time(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current());
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([self::presence('Robin T.')]));

        $html = (string) $this->get('/hardware', [...InPlace::read(WhosHereScreen::STATUS), 'MH-Read-Again' => WhosHereScreen::STATUS])->assertOk()->getContent();

        $parts = InPlace::parts($html, WhosHereScreen::STATUS.' '.WhosHereScreen::ROSTER.' '.WhosHereScreen::TIME);
        $this->assertStringContainsString('Robin T.', $parts[WhosHereScreen::ROSTER]);
        $this->assertStringContainsString('Updated', $parts[WhosHereScreen::STATUS]);
        $this->assertStringContainsString('14:05', $parts[WhosHereScreen::TIME]);
    }

    public function test_a_read_again_that_fails_while_the_names_are_recent_draws_the_line_alone_so_the_names_and_their_time_stay(): void
    {
        $this->withSession([HardwareKeys::SESSION => ['pace' => 60, 'readAt' => $this->now->getTimestamp() - WhosHereScreen::STALE_SECONDS] + self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 503, A::refusal('unavailable', 'The member system could not be reached just now. Try again in a minute.'));

        $document = $this->readAgain();

        $status = $document->getElementById(WhosHereScreen::STATUS);
        $this->assertNotNull($status, 'The line is drawn, so the screen goes on reading.');
        $this->assertSame('Not updated since', trim($status->textContent ?? ''));
        $this->assertSame('30', $status->getAttribute('data-mh-read-again'), 'It keeps the pace the server answered before.');
        $this->assertNull($document->getElementById(WhosHereScreen::ROSTER), 'No roster is drawn, so the names drawn stay.');
        $this->assertNull($document->getElementById(WhosHereScreen::TIME), 'No time is drawn, so the time of the last read answered stays.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/presences'));
    }

    public function test_a_read_again_that_fails_once_the_names_are_older_than_the_bound_clears_them_and_says_since_when(): void
    {
        foreach ([[WhosHereScreen::STALE_SECONDS + 60, '13:59'], [86_400, $this->now->modify('-1 day')->format('D j M').', 14:05']] as [$ago, $shown]) {
            $this->withSession([HardwareKeys::SESSION => ['pace' => 60, 'readAt' => $this->now->getTimestamp() - $ago] + self::kept()]);
            $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current());
            $this->api->answer('GET', '/api/v1/presences', 503, A::refusal('unavailable', 'The member system could not be reached just now. Try again in a minute.'));

            $document = $this->readAgain();

            $roster = $document->getElementById(WhosHereScreen::ROSTER);
            $this->assertNotNull($roster, 'The roster is drawn again, with no names in it.');
            $this->assertStringNotContainsString('in the building', (string) $roster->textContent);
            $this->assertSame([], iterator_to_array($roster->querySelectorAll('[data-testid="presenceName"]')));
            $this->assertStringContainsString('The member system could not be reached just now.', (string) $roster->textContent);
            $this->assertSame('Not updated since', trim($document->getElementById(WhosHereScreen::STATUS)->textContent ?? ''));
            $this->assertSame($shown, trim($document->getElementById(WhosHereScreen::TIME)->textContent ?? ''), 'The time of the last read answered, with its day where it is not today.');
        }
    }

    public function test_a_whole_load_that_fails_draws_the_roster_and_the_time_and_reads_again_at_the_default_pace(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 503, A::refusal('unavailable', 'The member system could not be reached just now. Try again in a minute.'));

        $document = HTMLDocument::createFromString((string) $this->get('/hardware')->assertOk()->getContent(), LIBXML_NOERROR);

        $roster = $document->getElementById(WhosHereScreen::ROSTER);
        $this->assertNotNull($roster, 'The roster is a part, so the first read answered draws the names into it.');
        $this->assertStringContainsString('The member system could not be reached just now.', (string) $roster->textContent);
        $this->assertNotNull($document->getElementById(WhosHereScreen::TIME));
        $status = $document->getElementById(WhosHereScreen::STATUS);
        $this->assertNotNull($status);
        $this->assertSame('Not updated', trim($status->textContent ?? ''), 'No read was ever answered, so no time follows.');
        $this->assertSame((string) intdiv(WhosHereScreen::DEFAULT_PACE_SECONDS, 2), $status->getAttribute('data-mh-read-again'), 'With no pace answered yet it reads at the default.');
    }

    public function test_a_refused_roster_on_a_whole_load_is_drawn_in_the_roster_with_the_time_of_the_last_read_answered(): void
    {
        $this->withSession([HardwareKeys::SESSION => ['readAt' => $this->now->getTimestamp() - 120] + self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current());
        $this->api->answer('GET', '/api/v1/presences', 403, A::refusal('addressNotAllowed', 'This screen works only from inside the building.'));

        $document = HTMLDocument::createFromString((string) $this->get('/hardware')->assertOk()->getContent(), LIBXML_NOERROR);

        $this->assertStringContainsString('This screen works only from inside the building.', (string) $document->getElementById(WhosHereScreen::ROSTER)?->textContent);
        $this->assertSame('Not updated since', trim((string) $document->getElementById(WhosHereScreen::STATUS)?->textContent));
        $this->assertSame('14:03', trim((string) $document->getElementById(WhosHereScreen::TIME)?->textContent));
    }

    public function test_the_roster_and_its_words_declare_they_stay_good_for_five_minutes_with_words_for_after(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current());
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([self::presence('Robin T.')]));

        $document = HTMLDocument::createFromString((string) $this->get('/hardware')->assertOk()->getContent(), LIBXML_NOERROR);

        $this->assertSame(300, WhosHereScreen::STALE_SECONDS);
        foreach ([WhosHereScreen::ROSTER, WhosHereScreen::STATUS] as $id) {
            $this->assertSame('300', $document->getElementById($id)?->getAttribute('data-mh-good-for'), "{$id} declares its life.");
            $words = $document->querySelector('template[data-mh-stale-for="'.$id.'"]');
            $this->assertNotNull($words, "{$id} has its own words for after.");
            $this->assertNull($words->closest('[data-mh-part]'), 'The words stand beside the parts, so no redraw takes them.');
        }
        $this->assertStringContainsString(PresenceWords::STALE, (string) $document->querySelector('template[data-mh-stale-for="'.WhosHereScreen::ROSTER.'"]')?->innerHTML);
        $this->assertStringNotContainsString('Robin', (string) $document->querySelector('template[data-mh-stale-for="'.WhosHereScreen::ROSTER.'"]')?->innerHTML);
    }

    public function test_a_read_answered_keeps_its_moment_beside_the_key(): void
    {
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current());
        $this->api->answer('GET', '/api/v1/presences', 200, A::list([]));

        $this->get('/hardware')->assertOk();

        $this->assertSame($this->now->getTimestamp(), $this->app->make(HardwareKeys::class)->readAt());
    }

    /**
     * The screen as its line's own read of it is answered.
     */
    private function readAgain(): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $this->get('/hardware', [...InPlace::read(WhosHereScreen::STATUS), 'MH-Read-Again' => WhosHereScreen::STATUS])->assertOk()->getContent(), LIBXML_NOERROR);
    }

    /**
     * Assert that a page is the who's-here screen: on the page shell with no menu and no link at all,
     * with no style attribute and no inline script.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private static function assertScreen(TestResponse $page): void
    {
        $html = (string) $page->getContent();
        self::assertStringNotContainsString('mh-menu-button', $html, 'No menu.');
        self::assertStringNotContainsString('adminNavigation', $html);
        self::assertSame([], iterator_to_array(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('main a[href], header a[href], footer a[href]')), 'Nothing a touch could follow.');
        self::assertStringNotContainsString('data-testid="sourceLink"', $html);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html);
        self::assertStringNotContainsString(self::KEY, $html);
    }

    /**
     * What the session keeps of a browser set up as the who's-here screen.
     *
     * @return array<string, mixed>
     */
    public static function kept(string $key = self::KEY): array
    {
        return ['key' => $key, 'name' => 'Front screen', 'type' => 'whosHereScreen', 'pace' => null];
    }

    /**
     * A who's-here screen as the API answers it.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the sample's.
     * @return array<string, mixed>
     */
    public static function hardware(array $fields = []): array
    {
        return $fields + [
            'id' => A::id('frontScreen'), 'name' => 'Front screen', 'createdAt' => A::MOMENT, 'type' => 'whosHereScreen', 'credentialTypes' => ['badge'], 'location' => null, 'area' => null,
            'inService' => true, 'outOfServiceReason' => null, 'state' => 'online', 'setUpExpiresAt' => null, 'lastSeenAt' => A::MOMENT, 'software' => null, 'pointedAt' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass], 'demonstration' => null, 'key' => null, 'addedBy' => null,
        ];
    }

    /**
     * The hardware's read of itself, as the API answers it.
     *
     * @param  array<string, mixed>  $hardware  Fields of the hardware in place of the sample's.
     * @return array<string, mixed>
     */
    public static function current(array $hardware = []): array
    {
        return ['name' => 'Key of Front screen', 'permissionsHeld' => ['access.presence.view'], 'heartbeatIntervalSeconds' => 60, 'expiresAt' => null, 'hardware' => self::hardware($hardware)];
    }

    /**
     * The set-up's answer.
     *
     * @param  string  $key  The key it hands out.
     * @return array<string, mixed>
     */
    public static function handedOut(string $key): array
    {
        return ['key' => $key, 'hardware' => self::hardware()];
    }

    /**
     * One person on the roster, as the API answers them.
     *
     * @param  string  $name  Their name, shortened as a reader shows it.
     * @param  ?string  $person  The word their id is made from, where the caller may see people.
     * @param  string  $area  The word of the id of the area at the top they are in.
     * @param  string  $areaName  Its name.
     * @return array<string, mixed>
     */
    public static function presence(string $name, ?string $person = null, string $area = 'main', string $areaName = 'Main building'): array
    {
        return ['name' => $name, 'area' => ['id' => A::id($area), 'name' => $areaName], 'lastCheckAt' => CarbonImmutable::now('UTC')->setTime(13, 40)->format('Y-m-d\TH:i:s\Z'), 'personId' => $person === null ? null : A::id($person)];
    }
}
