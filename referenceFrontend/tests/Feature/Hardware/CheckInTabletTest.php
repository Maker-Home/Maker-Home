<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Hardware\Tablet\ShowTabletClass;
use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Http\Middleware\AnswerModal;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\TabletAnswers;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletWords;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Session\EncryptedStore;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;
use Tests\Support\RoutedApiTransport;
use Tests\TestCase;

/**
 * A check-in tablet's screen at the door (docs/design.md HW-11, EVT-9, AGR-6, HW-7), with the client
 * faked and the clock stopped. It is access, on a device left unattended, so what it may show and send
 * is tested in full: idle and pointed, each with nothing a touch could follow and nothing of a person;
 * the read again that turns it idle, and the one that leads it to its class; the search from the third
 * letter, none under it, the line for no match, each match a button with the name alone; a check-in by
 * scan and by name at the meeting of today, never with allowEarly, and its answer for its seconds; too
 * early; refusals in the server's words; Sign {title}, which makes a code request and opens the
 * tablet's signing page with the secret kept for it alone; and the code and the name typed kept in no
 * page, session, log line or address.
 */
final class CheckInTabletTest extends TestCase
{
    /** The tablet's key, as the session keeps it. */
    public const string KEY = 'mhk_theTabletsOwnKeyNeverShown0123456789ab';

    /** A code as a desk scanner types it: a badge's text. */
    private const string CODE = 'MHB1.Tq8Lr2TzKc6Nv4Yb9Jd3Hs5Fx7Gm1Pa0Ue.k3Vt9Rz2Qw6Ly8Nc4Bd1Hf5Xs7Jm0Gq';

    /** A name as it is typed. */
    private const string TYPED = 'amy arr';

    /** The class the tablet is pointed at. */
    private const string CLASS_WORD = 'woodClass';

    /** The API, scripted by route. */
    private RoutedApiTransport $api;

    /** The moment the test runs at. */
    private CarbonImmutable $now;

    /** The frontend's log. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(17, 50);
        $this->travelTo($this->now);
        $this->api = new RoutedApiTransport;
        $this->api->fallback('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->app->instance(ApiTransport::class, $this->api);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->withSession([HardwareKeys::SESSION => self::kept()]);
    }

    public function test_the_hardwares_page_of_a_tablet_leads_to_the_tablets_own_page(): void
    {
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(null));

        $this->get('/hardware')->assertRedirect('/hardware/tablet');
    }

    public function test_an_idle_tablet_says_it_is_not_pointed_and_how_and_draws_nothing_a_touch_could_follow(): void
    {
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(null));

        $page = $this->get('/hardware/tablet')->assertOk();

        $page->assertSeeInOrder([TabletWords::IDLE, TabletWords::IDLE_HOW]);
        self::assertKiosk($page);
        $page->assertHeader('Cache-Control', 'no-cache, private');
        $status = self::document($page)->getElementById(ShowTabletClass::STATUS);
        $this->assertNotNull($status);
        $this->assertSame('30', $status->getAttribute('data-mh-read-again'), 'It reads again every half of the pace the server answered.');
        $this->assertSame((string) ShowTabletClass::STALE_SECONDS, $status->getAttribute('data-mh-good-for'));
        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['path'] !== '/api/v1/integrationKeys/current')), 'An idle tablet reads nothing but itself.');
    }

    public function test_a_pointed_tablet_leads_to_its_class_whose_title_is_the_heading_with_the_scan_and_the_name_and_nothing_of_its_people(): void
    {
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));

        $this->get('/hardware/tablet')->assertRedirect(self::screen());
        $page = $this->get(self::screen())->assertOk();

        $document = self::document($page);
        $this->assertSame('Woodshop basics', trim((string) $document->querySelector('[data-testid="tabletTitle"]')?->textContent));
        $page->assertSeeInOrder([TabletWords::SCAN, TabletWords::SCAN_FIELD, TabletWords::TYPE]);
        $this->assertSame(ShowTabletClass::ANSWERED, $document->getElementById('scanForm')?->getAttribute('data-mh-target'));
        $this->assertSame('', $document->querySelector('#scanForm input[name="credential"]')?->getAttribute('value'));
        $this->assertTrue((bool) $document->getElementById('scanPanel')?->hasAttribute('hidden'), 'The camera is drawn hidden, for the script to show.');
        $this->assertSame(self::screen(), $document->getElementById('tabletSearchForm')?->getAttribute('action'));
        $this->assertSame('', trim((string) $document->getElementById(ShowTabletClass::MATCHES)?->textContent));
        self::assertKiosk($page);
        $page->assertSee('/assets/hardware/tablet.js', false)->assertSee('/assets/portal/scan.js', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/registrations'), 'No roster is read.');
        $this->assertSame(['GET /api/v1/integrationKeys/current', 'GET /api/v1/integrationKeys/current'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->callsBesideTheOrganization()));
    }

    public function test_a_read_again_turns_the_tablet_idle_once_it_is_not_pointed_at_this_class_and_an_idle_one_leads_to_its_class(): void
    {
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(null));
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(['eventId' => A::id('otherClass'), 'title' => 'Another class']));
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));

        $this->get(self::screen(), self::quiet())->assertStatus(303)->assertRedirect('/hardware/tablet');
        $this->get(self::screen(), self::quiet())->assertStatus(303)->assertRedirect('/hardware/tablet');
        $this->get('/hardware/tablet', self::quiet())->assertStatus(303)->assertRedirect(self::screen());
    }

    public function test_a_read_again_that_is_refused_says_so_in_the_line_in_the_servers_words(): void
    {
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 503, A::refusal('unavailable', 'The member system could not be reached just now.'));

        $line = InPlace::part((string) $this->get(self::screen(), self::quiet())->assertOk()->getContent(), ShowTabletClass::STATUS);

        $this->assertStringContainsString('The member system could not be reached just now.', $line);
    }

    public function test_a_key_the_server_no_longer_takes_is_forgotten_and_leads_to_the_set_up_page(): void
    {
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 401, A::refusal('noCredential', 'This key is not one the system takes.'));

        $this->get(self::screen())->assertRedirect('/hardware/setUp');

        $this->assertNull(session(HardwareKeys::SESSION));
    }

    public function test_no_matches_are_asked_for_or_drawn_under_three_letters_with_spaces_and_hyphens_not_counted(): void
    {
        foreach (['A', 'Am', 'a - m', ' -- '] as $typed) {
            $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));

            $matches = InPlace::part((string) $this->post(self::screen(), ['name' => $typed])->assertOk()->getContent(), ShowTabletClass::MATCHES);

            $this->assertSame('', trim(strip_tags($matches)), "{$typed} draws nothing.");
        }
        $this->assertSame([], $this->api->callsTo('GET', self::path('registrationSearch')));
    }

    public function test_from_the_third_letter_each_match_is_a_large_button_with_the_name_alone_that_checks_them_in(): void
    {
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));
        $this->api->answer('GET', self::path('registrationSearch'), 200, ['items' => [['etag' => '"r53569698c1ac2aa87b7b3e69d6aee7f7"', 'registrationId' => A::id('amy'), 'name' => 'Amy Arrived'], ['etag' => '"rb0bb8c44d0873ea0f7bb10a4eafbdc6f"', 'registrationId' => A::id('arlo'), 'name' => 'Arlo Arrives']]]);

        $page = $this->post(self::screen(), ['name' => ' '.self::TYPED.' '])->assertOk();

        $this->assertSame(['name' => self::TYPED], $this->api->callsTo('GET', self::path('registrationSearch'))[0]['query'], 'What was typed is sent trimmed, in the call alone.');
        $document = self::document($page);
        $forms = iterator_to_array($document->querySelectorAll('#'.ShowTabletClass::MATCHES.' form'));
        $this->assertCount(2, $forms);
        $this->assertSame(['Amy Arrived', 'Arlo Arrives'], array_map(static fn (Element $form): string => trim((string) $form->textContent), $forms), 'Each holds the name alone.');
        $this->assertSame(self::screen().'/registrations/'.A::id('amy').'/checkIn', $forms[0]->getAttribute('action'));
        $this->assertSame(ShowTabletClass::ANSWERED, $forms[0]->getAttribute('data-mh-target'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $forms[0]->querySelector('input[name="idempotencyKey"]')?->getAttribute('value'));
        $this->assertNotSame($forms[0]->querySelector('input[name="idempotencyKey"]')?->getAttribute('value'), $forms[1]->querySelector('input[name="idempotencyKey"]')?->getAttribute('value'), 'Each press carries its own key.');
        $this->assertStringContainsString('btn-lg', (string) $forms[0]->querySelector('button')?->getAttribute('class'));
        $this->assertSame('', $document->querySelector('#tabletSearchForm input[name="name"]')?->getAttribute('value'), 'The field is not drawn back with what was typed.');
        $this->assertStringNotContainsString(self::TYPED, (string) $page->getContent());
    }

    public function test_no_match_says_to_ask_the_instructor(): void
    {
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));
        $this->api->answer('GET', self::path('registrationSearch'), 200, ['items' => []]);

        $matches = InPlace::part((string) $this->post(self::screen(), ['name' => self::TYPED])->assertOk()->getContent(), ShowTabletClass::MATCHES);

        $this->assertStringContainsString(TabletWords::NO_MATCH, $matches);
    }

    public function test_a_check_in_by_scan_is_made_at_the_meeting_its_own_read_names_with_the_code_and_a_key_made_for_it_and_never_allow_early(): void
    {
        $this->scriptClass();
        $this->api->answer('POST', self::path('checkIns'), 201, self::checkInAnswer());

        $this->post(self::screen().'/scan', ['credential' => self::CODE, 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::screen());

        $call = $this->api->callsTo('POST', self::path('checkIns'))[0];
        $this->assertSame(['meetingId' => A::id(self::CLASS_WORD.'m1'), 'credential' => self::CODE], $call['body'], 'The meeting its own read names, the code, and no allowEarly.');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $call['headers']['Idempotency-Key'] ?? '');
        $this->assertNotSame(str_repeat('a', 32), $call['headers']['Idempotency-Key']);
    }

    public function test_a_check_in_by_name_is_made_with_the_registration_and_the_presses_key_and_never_allow_early(): void
    {
        $this->scriptClass();
        $this->api->answer('POST', self::path('checkIns'), 201, self::checkInAnswer());

        $this->post(self::screen().'/registrations/'.A::id('amy').'/checkIn', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::screen());

        $call = $this->api->callsTo('POST', self::path('checkIns'))[0];
        $this->assertSame(['meetingId' => A::id(self::CLASS_WORD.'m1'), 'eventRegistrationId' => A::id('amy')], $call['body']);
        $this->assertSame(str_repeat('b', 32), $call['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_check_in_in_place_draws_its_answer_for_five_seconds_and_the_name_and_its_matches_empty_and_nothing_else_of_the_person(): void
    {
        $this->scriptClass();
        $this->api->answer('POST', self::path('checkIns'), 201, self::checkInAnswer());
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));

        $this->call('POST', self::screen().'/registrations/'.A::id('amy').'/checkIn', ['idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::pressed(ShowTabletClass::ANSWERED, self::screen()))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::screen());
        $html = (string) $this->get(self::screen(), InPlace::read(ShowTabletClass::ANSWERED))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowTabletClass::ANSWERED);
        $answer = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById(ShowTabletClass::ANSWER);
        $this->assertNotNull($answer);
        $this->assertSame((string) TabletAnswers::SHOWN_SECONDS, $answer->getAttribute('data-mh-good-for'), 'It is cleared after five seconds.');
        $this->assertSame('Accepted: '.TabletWords::checkedIn('Amy Arrived'), preg_replace('/\s+/', ' ', trim((string) $answer->textContent)), 'The line alone, with the name the server answered.');
        $this->assertStringNotContainsString('<form', $parts[ShowTabletClass::ANSWER], 'A check-in taken offers nothing.');
        $this->assertStringContainsString('value=""', $parts[ShowTabletClass::SEARCH], 'The name\'s field is drawn empty.');
        $this->assertSame('', trim(strip_tags($parts[ShowTabletClass::MATCHES])), 'The matches are cleared.');
        $this->assertNotNull(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('template[data-mh-stale-for="'.ShowTabletClass::ANSWER.'"]'), 'The empty words it is cleared with stand beside it.');
        foreach (['amyP', 'guest', 'Sign', 'photo', 'classPass', '11:02'] as $more) {
            $this->assertStringNotContainsStringIgnoringCase($more, $parts[ShowTabletClass::ANSWER], "Nothing else of the person: {$more}.");
        }
    }

    public function test_too_early_says_when_check_in_opens_with_its_day_where_it_is_not_today_and_is_never_sent_again(): void
    {
        $this->scriptClass();
        $today = $this->now->setTime(17, 0);
        $later = $this->now->modify('+3 days')->setTime(17, 0);
        foreach ([$today, $later] as $opens) {
            $this->api->answer('POST', self::path('checkIns'), 409, ['error' => A::refusal('tooEarly', 'This class starts Today at 6:00 PM. Check them in anyway?')['error'] + ['opensAt' => $opens->format(C::MOMENT)]]);
        }

        $lines = [];
        foreach ([$today, $later] as $opens) {
            $this->post(self::screen().'/scan', ['credential' => self::CODE])->assertRedirect(self::screen());
            $lines[] = InPlace::part((string) $this->get(self::screen())->assertOk()->getContent(), ShowTabletClass::ANSWER);
        }

        $this->assertStringContainsString('Check-in opens at 5:00 PM.', $lines[0], 'On today, the time alone.');
        $this->assertStringContainsString('Check-in opens '.$later->format('l, F j').' at 5:00 PM.', $lines[1], 'On another day, with the day.');
        foreach ($lines as $answer) {
            $this->assertStringNotContainsString('anyway', $answer, 'Nobody stands behind the tablet to confirm.');
            $this->assertStringNotContainsString('<form', $answer);
        }
        $this->assertCount(2, $this->api->callsTo('POST', self::path('checkIns')), 'Each is sent once, and never with allowEarly.');
        foreach ($this->api->callsTo('POST', self::path('checkIns')) as $call) {
            $this->assertIsArray($call['body']);
            $this->assertArrayNotHasKey('allowEarly', $call['body']);
        }
    }

    public function test_a_private_class_checks_in_at_the_meeting_its_own_read_names_and_the_class_is_never_read(): void
    {
        $this->scriptClass();
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 404, A::refusal('notFound', 'There is no such event.'));
        $this->api->answer('POST', self::path('checkIns'), 201, self::checkInAnswer());

        $this->post(self::screen().'/registrations/'.A::id('amy').'/checkIn', ['idempotencyKey' => str_repeat('c', 32)])->assertRedirect(self::screen());
        $answer = InPlace::part((string) $this->get(self::screen())->assertOk()->getContent(), ShowTabletClass::ANSWER);

        $this->assertStringContainsString(TabletWords::checkedIn('Amy Arrived'), $answer);
        $this->assertSame(A::id(self::CLASS_WORD.'m1'), $this->api->callsTo('POST', self::path('checkIns'))[0]['body']['meetingId'] ?? null);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.A::id(self::CLASS_WORD)), 'The class is not read: its own read names the meeting.');
    }

    public function test_a_search_draws_no_answer_so_a_key_typed_clears_the_line_of_the_last_press_and_the_line_that_offers_sign_stays_fifteen_seconds(): void
    {
        $this->scriptClass();
        foreach ([1, 2] as $scan) {
            $this->api->answer('POST', self::path('checkIns'), 201, self::checkInAnswer(['etag' => '"r0a7bf17f643870b30f5368f715665f75"', 'checkedInAt' => null, 'waiverCurrent' => false, 'waiverStillToSign' => ['person'], 'waiverSigners' => ['person'], 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]));
        }

        $this->post(self::screen().'/scan', ['credential' => self::CODE])->assertRedirect(self::screen());
        $this->assertSame('15', self::document($this->get(self::screen())->assertOk())->getElementById(ShowTabletClass::ANSWER)?->getAttribute('data-mh-good-for'));
        $this->post(self::screen().'/scan', ['credential' => self::CODE])->assertRedirect(self::screen());
        $answer = InPlace::part((string) $this->post(self::screen(), ['name' => 'A'])->assertOk()->getContent(), ShowTabletClass::ANSWER);

        $this->assertSame('', trim(strip_tags($answer)), 'A search draws the line empty.');
    }

    public function test_the_matches_are_emptied_by_the_kits_own_life_for_a_part(): void
    {
        $this->scriptClass();

        $document = self::document($this->get(self::screen())->assertOk());

        $this->assertSame((string) ShowTabletClass::MATCHES_SECONDS, $document->getElementById(ShowTabletClass::MATCHES)?->getAttribute('data-mh-good-for'));
        $this->assertSame('30', (string) ShowTabletClass::MATCHES_SECONDS);
        $template = $document->querySelector('template[data-mh-stale-for="'.ShowTabletClass::MATCHES.'"]');
        $this->assertNotNull($template, 'The empty words they are cleared with stand beside them.');
        $this->assertSame('', trim((string) $template->innerHTML));
    }

    public function test_each_refusal_is_said_in_the_servers_words_and_one_that_may_have_gone_through_says_so(): void
    {
        $this->scriptClass();
        $refusals = [
            [422, ['error' => A::refusal('notRegistered', 'This person is not registered for this class.')['error'] + ['seatFree' => false]], 'This person is not registered for this class.', 'alert-danger'],
            [422, ['error' => A::refusal('credentialNotAccepted', 'This code is not known.')['error'] + ['reason' => 'credentialUnknown']], 'This code is not known.', 'alert-danger'],
            [409, A::refusal('alreadyCheckedIn', 'This person is checked in already.'), 'This person is checked in already.', 'alert-warning'],
            [429, A::refusal('overLimit', 'Too many check-ins were refused here. You can try again in a minute.'), 'Too many check-ins were refused here. You can try again in a minute.', 'alert-danger'],
            [500, A::refusal('unexpected', 'The member system failed.'), TabletWords::MAY_HAVE_GONE_THROUGH, 'alert-warning'],
        ];
        foreach ($refusals as [$status, $answer]) {
            $this->api->answer('POST', self::path('checkIns'), $status, $answer);
            $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));
        }
        foreach ($refusals as [, , $words, $tone]) {
            $this->post(self::screen().'/scan', ['credential' => self::CODE])->assertRedirect(self::screen());

            $answer = InPlace::part((string) $this->get(self::screen())->assertOk()->getContent(), ShowTabletClass::ANSWER);
            $this->assertStringContainsString($words, $answer);
            $this->assertStringContainsString($tone, $answer, $words);
        }
        $this->assertCount(count($refusals), $this->api->callsTo('POST', self::path('checkIns')), 'No refused scan is sent again by itself.');
    }

    public function test_a_check_in_that_waits_to_sign_offers_sign_and_its_title_which_makes_a_code_request_and_opens_the_tablets_signing_page(): void
    {
        $this->scriptClass();
        $this->api->answer('POST', self::path('checkIns'), 201, self::checkInAnswer(['etag' => '"r0a7bf17f643870b30f5368f715665f75"', 'checkedInAt' => null, 'waiverCurrent' => false, 'waiverStillToSign' => ['person'], 'waiverSigners' => ['person'], 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]));
        $this->api->answer('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));
        $this->api->answer('POST', '/api/v1/eventCheckIns/'.A::id('amyC').'/signatureRequests', 201, self::madeRequest());

        $this->post(self::screen().'/scan', ['credential' => self::CODE])->assertRedirect(self::screen());
        $document = self::document($this->get(self::screen())->assertOk());

        $answer = $document->getElementById(ShowTabletClass::ANSWER);
        $this->assertStringContainsString(TabletWords::toSign('Amy Arrived', 'Liability agreement'), (string) $answer?->textContent);
        $this->assertSame('15', $answer?->getAttribute('data-mh-good-for'), 'It stays fifteen seconds, long enough to press.');
        $form = $document->querySelector('[data-testid="tabletSignForm"]');
        $this->assertNotNull($form);
        $this->assertTrue($form->hasAttribute('data-mh-page'), 'The signing page is a page of its own.');
        $this->assertSame(self::screen().'/checkIns/'.A::id('amyC').'/signatureRequests', $form->getAttribute('action'));
        $this->assertSame('Sign Liability agreement', trim((string) $form->querySelector('button')?->textContent));

        $key = (string) $form->querySelector('input[name="idempotencyKey"]')?->getAttribute('value');
        $this->post((string) $form->getAttribute('action'), ['idempotencyKey' => $key])->assertRedirect('/hardware/sign/'.A::id('request'));

        $call = $this->api->callsTo('POST', '/api/v1/eventCheckIns/'.A::id('amyC').'/signatureRequests')[0];
        $this->assertSame(['delivery' => 'code'], $call['body']);
        $this->assertSame($key, $call['headers']['Idempotency-Key'] ?? null);
        $kept = (array) session(TabletSigning::SESSION);
        $this->assertSame([A::id('request'), self::requestSecret(), A::id(self::CLASS_WORD)], [$kept['id'] ?? null, $kept['secret'] ?? null, $kept['eventId'] ?? null], 'The code is kept for the tablet\'s page alone.');
        $this->assertSame($this->now->getTimestamp() + TabletSigning::WAIT_SECONDS, $kept['until'] ?? null);
        $this->assertNull(session(SigningCodes::SESSION), 'Not among the codes a phone keeps.');
    }

    public function test_the_code_and_the_name_typed_are_in_no_page_header_log_line_session_or_old_input(): void
    {
        $this->scriptClass();
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));
        foreach ([[201, self::checkInAnswer()], [422, ['error' => A::refusal('credentialNotAccepted', 'This code is not known.')['error'] + ['reason' => 'credentialUnknown']]], [500, A::refusal('unexpected', 'The member system failed.')]] as [$status, $answer]) {
            $this->api->answer('POST', self::path('checkIns'), $status, $answer);
        }
        $this->api->answer('GET', self::path('registrationSearch'), 200, ['items' => []]);
        $this->api->answer('GET', self::path('registrationSearch'), 503, A::refusal('unavailable', 'The member system could not be reached just now.'));

        $pages = [];
        for ($scan = 0; $scan < 3; $scan++) {
            $pages[] = $this->post(self::screen().'/scan', ['credential' => self::CODE]);
            $pages[] = $this->get(self::screen());
        }
        $pages[] = $this->post(self::screen(), ['name' => self::TYPED]);
        $pages[] = $this->post(self::screen(), ['name' => self::TYPED]);

        $this->assertNotSame([], $this->log->entries(), 'The refusals were logged, so the log is searched.');
        $stored = $this->storedEntry();
        $this->assertStringContainsString('_token', $stored, 'The entry searched is the session\'s.');
        foreach ([self::CODE, self::TYPED] as $secret) {
            foreach ($pages as $page) {
                $this->assertStringNotContainsString($secret, (string) $page->getContent());
                $this->assertStringNotContainsString($secret, (string) $page->headers);
            }
            $this->assertStringNotContainsString($secret, $this->logged());
            $this->assertStringNotContainsString($secret, $stored);
            $this->assertStringNotContainsString($secret, serialize($this->app['session.store']->all()));
        }
        $this->assertSame([], $this->app['session.store']->getOldInput());
    }

    /**
     * The class's screen.
     */
    private static function screen(): string
    {
        return 'http://localhost/hardware/tablet/'.A::id(self::CLASS_WORD);
    }

    /**
     * The API's path of an operation under the class.
     *
     * @param  string  $rest  What follows the class's path.
     */
    private static function path(string $rest): string
    {
        return '/api/v1/events/'.A::id(self::CLASS_WORD).'/'.$rest;
    }

    /**
     * The headers of the line's own read again of the page, as public/assets/parts.js sends them.
     *
     * @return array<string, string>
     */
    private static function quiet(): array
    {
        return ['MH-Read-Again' => ShowTabletClass::STATUS, 'Accept' => 'text/html'];
    }

    /**
     * Script the tablet's own read of itself, pointed at the class, for every call.
     */
    private function scriptClass(): void
    {
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, self::current(self::pointedAt()));
    }

    /**
     * What the session keeps of a browser set up as the tablet.
     *
     * @return array<string, mixed>
     */
    public static function kept(): array
    {
        return ['key' => self::KEY, 'name' => 'Door tablet', 'type' => 'checkInTablet', 'pace' => null];
    }

    /**
     * The class the tablet is pointed at, as its own read of itself answers it: with its meetings and the
     * meeting check-in is at now, this evening's, which opens an hour before it starts.
     *
     * @return array<string, mixed>
     */
    public static function pointedAt(): array
    {
        $now = CarbonImmutable::now('UTC');
        $meetings = [];
        foreach ([-1, 0, 1] as $at => $days) {
            $starts = $now->modify(($days >= 0 ? '+' : '').$days.' day')->setTime(18, 0);
            $meetings[] = ['id' => A::id(self::CLASS_WORD.'m'.$at), 'etag' => '"rd527d2cb05a0ff02ab5d138cf2610ddf"', 'startsAt' => $starts->format(C::MOMENT), 'endsAt' => $starts->modify('+2 hours')->format(C::MOMENT), 'day' => $starts->format('Y-m-d')];
        }
        $tonight = $now->setTime(18, 0);

        return ['eventId' => A::id(self::CLASS_WORD), 'title' => 'Woodshop basics', 'meetings' => $meetings, 'checkIn' => [
            'meetingId' => A::id(self::CLASS_WORD.'m1'), 'opensAt' => $tonight->modify('-1 hour')->format(C::MOMENT), 'closesAt' => $tonight->modify('+2 hours 15 minutes')->format(C::MOMENT),
        ]];
    }

    /**
     * The tablet's read of itself, as the API answers it.
     *
     * @param  ?array<string, mixed>  $pointedAt  The class it is pointed at; null for none.
     * @return array<string, mixed>
     */
    public static function current(?array $pointedAt): array
    {
        return ['etag' => '"r32dc31876aa2cc1d908e7f671a98a481"', 'name' => 'Key of Door tablet', 'permissionsHeld' => ['events.checkIn.make'], 'heartbeatIntervalSeconds' => 60, 'expiresAt' => null, 'hardware' => HardwarePagesTest::hardware([
            'id' => A::id('doorTablet'), 'name' => 'Door tablet', 'type' => 'checkInTablet', 'pointedAt' => $pointedAt, 'session' => null, 'unlockedUntil' => null,
        ])];
    }

    /**
     * A check-in of the person registered, as checking in answers it.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    public static function checkInAnswer(array $fields = []): array
    {
        $at = CarbonImmutable::now('UTC')->setTime(11, 2)->format(C::MOMENT);

        return [
            'id' => A::id('amyC'),
            'etag' => '"r4f1499437d8274020a8e2188101edcdf"', 'meetingId' => A::id(self::CLASS_WORD.'m1'), 'eventRegistrationId' => A::id('amy'), 'person' => ['id' => A::id('amyP'), 'etag' => '"r09e8250c63c37a9ca7bab28ef97c651d"', 'name' => 'Amy Arrived'],
            'guestCount' => 2, 'guestsPresent' => 2, 'arrivedAt' => $at, 'checkedInAt' => $at, 'waiverCurrent' => true, 'waiverStillToSign' => [], 'waiverSigners' => ['person'], 'toSign' => [], 'late' => false, 'leftEarly' => false, 'credentialType' => 'classPass', ...$fields,
        ];
    }

    /**
     * The secret of the code request the tablet makes.
     */
    public static function requestSecret(): string
    {
        return 'theTabletsCodeSecretOfTwoHundredFiftySixBitsNeverShownAbcdef';
    }

    /**
     * The code request as making it answers.
     *
     * @return array<string, mixed>
     */
    public static function madeRequest(): array
    {
        return [
            'id' => A::id('request'),
            'etag' => '"r143ebccaf08183c1a45857197dee9330"', 'status' => 'open', 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format(C::MOMENT), 'agreement' => null,
            'forName' => 'Amy Arrived', 'stillToSign' => ['person'], 'signers' => ['person'], 'event' => null, 'secret' => self::requestSecret(),
            'eventCheckInId' => A::id('amyC'), 'delivery' => 'code', 'createdBy' => null, 'createdAt' => CarbonImmutable::now('UTC')->format(C::MOMENT),
            'addressHint' => null, 'addressTyped' => false, 'signedAt' => null,
        ];
    }

    /**
     * A page as a document.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private static function document(TestResponse $page): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
    }

    /**
     * Assert that a page is the tablet's own: on the page shell with no menu and nothing a touch could
     * follow but the links allowed, no style attribute and no inline script, and never the key.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  list<string>  $links  The addresses of the only links a touch may follow, in the page's order: none unless given.
     */
    public static function assertKiosk(TestResponse $page, array $links = []): void
    {
        $html = (string) $page->getContent();
        self::assertStringNotContainsString('mh-menu-button', $html, 'No menu.');
        $found = iterator_to_array(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('main a[href], header a[href], footer a[href]'));
        self::assertSame($links, array_map(static fn (Element $link): string => (string) $link->getAttribute('href'), $found), 'Nothing a touch could follow but the links allowed.');
        self::assertStringNotContainsString('data-testid="sourceLink"', $html);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html);
        self::assertStringNotContainsString(self::KEY, $html);
    }

    /**
     * Every entry of the log as text.
     */
    private function logged(): string
    {
        $text = '';
        foreach ($this->log->entries() as $entry) {
            $text .= $entry['message']."\n";
            foreach ($entry['context'] as $field => $value) {
                $text .= $field.': '.($value instanceof \Throwable ? (string) $value : print_r($value, true))."\n";
            }
        }

        return $text;
    }

    /**
     * The session's entry as it was written to its store, decrypted.
     */
    private function storedEntry(): string
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $stored = $session->getHandler()->read($session->getId());
        if ($stored === false || $stored === '') {
            return '';
        }
        $entry = $session->getEncrypter()->decrypt($stored);
        $this->assertIsString($entry);

        return $entry;
    }
}
