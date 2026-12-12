<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Kit\SendScanSample;
use App\Http\Controllers\Kit\ShowRosterParts;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Session\EncryptedStore;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;
use Tests\Support\PricingLevelAnswers;

/**
 * A code scanned on the teaching card (docs/design.md POR-12, EVT-9, SEC-19), with the client faked: the
 * panel drawn hidden where the person may take attendance and not where they may not; the scan's call
 * with the code, the meeting and a key made for it; each answer's tone and words in the panel; the second
 * factor's lead; the script and the decoder's address on the card and on no other page; the decoder's
 * folder; and the code kept in no page, header, log line, session or old input after a scan of each
 * outcome.
 */
final class TeachingScanTest extends PortalTestCase
{
    /** The class the tests open. */
    private const string CLASS_WORD = 'woodClass';

    /** A code as the camera reads it: a class pass's text. */
    private const string CODE = 'MHP1.Wq8Lr2TzKc6Nv4Yb9Jd3Hs5Fx7Gm1Pa0Ue.k3Vt9Rz2Qw6Ly8Nc4Bd1Hf5Xs7Jm0Gp';

    /** The API's path for checking a person in. */
    private const string CHECK_INS = '/api/v1/events/%s/checkIns';

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    /** The frontend's log. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->giveClassesReads();
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/courses/'.A::id('course'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
    }

    public function test_the_panel_is_drawn_hidden_above_the_roster_where_the_person_may_take_attendance_with_its_form_and_its_script(): void
    {
        $this->signInTeaching();
        $this->scriptRoster(true);

        $page = $this->get(self::card())->assertOk();
        $html = (string) $page->getContent();

        $this->assertMatchesRegularExpression('#<div id="scanPanel" class="mb-3" data-mh-scan data-mh-scan-decoder="/assets/vendor/jsqr/jsQR\.js\?v=\d+" data-mh-tour-target="scanPanel" hidden>#', $html);
        $this->assertMatchesRegularExpression('#<video playsinline muted data-mh-scan-video></video>#', $html);
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(self::card(), '#').'/scan" id="scanForm" hidden data-mh-target="'.ShowTeachingCard::SCAN.'">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="credential" value="">\s*</form>#', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/scan\.js\?v=\d+" defer></script>#', $html);
        $this->assertLessThan(strpos($html, 'id="cardRoster"'), strpos($html, 'id="scanPanel"'), 'The panel stands above the roster.');
        $this->assertStringNotContainsString('idempotencyKey" value', substr($html, (int) strpos($html, 'id="scanForm"'), 400), 'The scan\'s form carries no key.');
    }

    public function test_the_panel_and_its_script_are_not_drawn_where_the_person_may_not_take_attendance(): void
    {
        $this->signInTeaching();
        $this->scriptRoster(false);

        $html = (string) $this->get(self::card())->assertOk()->getContent();

        $this->assertStringContainsString('id="cardRoster"', $html, 'The roster is drawn.');
        $this->assertStringNotContainsString('id="scanPanel"', $html);
        $this->assertStringNotContainsString('scan.js', $html);
        $this->assertStringNotContainsString('jsQR.js', $html);
    }

    public function test_no_other_page_carries_the_script_or_the_decoders_address(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/events', 200, A::list([$this->tonight(true)]));

        foreach (['/portal', '/portal/classes'] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('<script src="/assets/', $html, $url.' draws its scripts.');
            $this->assertStringNotContainsString('scan.js', $html, $url);
            $this->assertStringNotContainsString('jsQR.js', $html, $url);
        }
    }

    public function test_a_scan_calls_check_in_with_the_code_and_the_meeting_and_a_key_made_for_it_and_comes_back_to_the_roster(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', $this->checkIns(), 201, self::checkInResponse());

        $this->post(self::card().'/scan', ['credential' => self::CODE, 'idempotencyKey' => str_repeat('a', 32)])->assertStatus(303)->assertRedirect(self::card());

        $call = $this->api->callsTo('POST', $this->checkIns())[0];
        $this->assertSame(['meetingId' => A::id(self::CLASS_WORD.'m0'), 'credential' => self::CODE], $call['body']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $call['headers']['Idempotency-Key'] ?? '');
        $this->assertNotSame(str_repeat('a', 32), $call['headers']['Idempotency-Key'], 'The key is the frontend\'s, made for this scan.');
    }

    public function test_each_answer_is_drawn_in_the_panel_in_its_tone_and_words(): void
    {
        $this->signInTeaching();
        $this->scriptRoster(true);
        $already = self::checkInResponse(['checkedInAt' => $this->now->setTime(11, 42)->format(C::MOMENT)]);
        $answers = [
            [201, self::checkInResponse(), 'accepted', 'Accepted', 'Amy Arrived is checked in.'],
            [201, self::checkInResponse(['etag' => '"r679982e9cef254aa2826d37104b5417a"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]), 'warning', 'Warning', 'Amy Arrived has arrived. They can\'t be checked in until they sign Liability agreement.'],
            [409, ['error' => A::refusal('alreadyCheckedIn', 'This person is checked in already.')['error'] + ['checkIn' => $already]], 'warning', 'Warning', 'Amy Arrived was already checked in at 11:42 AM.'],
            [409, A::refusal('alreadyCheckedIn', 'This person is checked in already.'), 'warning', 'Warning', 'This person is checked in already.'],
            [422, ['error' => A::refusal('notRegistered', 'This person is not registered for this class. A seat is free.')['error'] + ['seatFree' => true]], 'refused', 'Not accepted', 'This person is not registered for this class. A seat is free.', true],
            [422, ['error' => A::refusal('credentialNotAccepted', 'This code is not known.')['error'] + ['reason' => 'credentialUnknown']], 'refused', 'Not accepted', 'This code is not known.'],
            [429, A::refusal('overLimit', 'Too many codes were not found. Wait a while.'), 'refused', 'Not accepted', 'Too many codes were not found. Wait a while.'],
            [500, A::refusal('unexpected', 'The member system failed. Try again in a minute.'), 'warning', 'Warning', 'This may have gone through. Check the roster.'],
        ];
        foreach ($answers as [$status, $answer]) {
            $this->api->respond('POST', $this->checkIns(), $status, $answer);
        }
        $offer = '<span class="d-block mt-2"><button type="submit" class="btn mh-btn--soft" form="walkInNewCode" data-mh-tour-target="addWalkIn" data-testid="scanWalkIn">Add a walk-in</button></span>';
        foreach ($answers as $answer) {
            [, , $tone, $word, $words] = $answer;
            $offered = $answer[5] ?? false;
            $this->post(self::card().'/scan', ['credential' => self::CODE])->assertRedirect(self::card());

            $page = $this->get(self::card())->assertOk();
            $this->assertMatchesRegularExpression('#<p class="mh-scan__answer mh-scan__answer--'.$tone.'" role="status" data-testid="scanPanelAnswer"><svg.*?</svg>\s*<span class="mh-scan__word visually-hidden">'.$word.':</span>\s*'.preg_quote(e($words), '#').($offered === true ? preg_quote($offer, '#') : '').'</p>#s', (string) $page->getContent(), $words);
            $page->assertDontSee('data-testid="scanRefused"', false);
        }
        $this->get(self::card())->assertOk()->assertSee('<p class="mh-scan__answer" role="status" data-testid="scanPanelAnswer"></p>', false);
    }

    public function test_a_scan_in_place_draws_its_answer_and_its_offer_in_the_panel_with_the_roster(): void
    {
        $this->signInTeaching();
        $this->scriptRoster(true);
        $this->api->respond('POST', $this->checkIns(), 422, ['error' => A::refusal('notRegistered', 'This person is not registered for this class. A seat is free.')['error'] + ['seatFree' => true]]);

        $this->call('POST', self::card().'/scan', ['credential' => self::CODE], [], [], InPlace::pressed(ShowTeachingCard::SCAN, self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::SCAN))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowTeachingCard::SCAN);
        $this->assertMatchesRegularExpression('#data-testid="scanPanelAnswer">.*?This person is not registered for this class\. A seat is free\..*?form="walkInNewCode"[^>]*>Add a walk-in</button>#s', $parts['cardScan'], 'The answer and its offer are drawn in the panel.');
        $this->assertStringContainsString('<video playsinline="" muted="" data-mh-scan-video=""></video>', $parts['cardScan'], 'The panel holds the camera\'s view, which the script keeps.');
        $this->assertStringContainsString('id="walkInNewCode" data-mh-target="'.ShowTeachingCard::SCAN.'"', $parts['cardCodes'], 'The offer sends the walk-in\'s form, which names the same parts.');
        $this->assertStringContainsString('Amy Arrived', $parts['cardRoster']);
    }

    public function test_a_scan_refused_for_the_second_factor_leads_to_it_as_a_mark_does_and_keeps_no_code(): void
    {
        $this->signInTeaching();
        $this->scriptRoster(true);
        $this->api->respond('POST', $this->checkIns(), 403, A::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $sent = $this->post(self::card().'/scan', ['credential' => self::CODE])->assertRedirect(self::card());

        $this->assertEmpty(session(Reauthentications::SESSION_KEY, []), 'No form waits for the dialog: the code is never kept.');
        $page = $this->get(self::card())->assertOk();
        $page->assertSee('data-testid="scanRefused"', false)->assertSeeText('Give your second factor again.')
            ->assertSee('data-testid="confirmDialog"', false)->assertSee('href="#confirmDialog"', false);
        $this->assertKeptNowhere($sent, $page);
    }

    public function test_the_code_is_in_no_page_header_log_line_session_or_old_input_after_a_scan_of_each_outcome(): void
    {
        $this->signInTeaching();
        $this->scriptRoster(true);
        $this->api->fallback('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);
        $outcomes = [
            [201, self::checkInResponse()],
            [201, self::checkInResponse(['etag' => '"r679982e9cef254aa2826d37104b5417a"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])],
            [409, ['error' => A::refusal('alreadyCheckedIn', 'This person is checked in already.')['error'] + ['checkIn' => self::checkInResponse()]]],
            [422, ['error' => A::refusal('notRegistered', 'This person is not registered for this class.')['error'] + ['seatFree' => false]]],
            [422, ['error' => A::refusal('credentialNotAccepted', 'This code is not known.')['error'] + ['reason' => 'credentialUnknown']]],
            [500, A::refusal('unexpected', 'The member system failed.')],
            [403, A::refusal('secondFactorNeeded', 'Give your second factor again.')],
        ];
        foreach ($outcomes as [$status, $answer]) {
            $this->api->respond('POST', $this->checkIns(), $status, $answer);
        }
        foreach (array_keys($outcomes) as $outcome) {
            $sent = $this->post(self::card().'/scan', ['credential' => self::CODE]);
            $this->assertSame(self::CODE, $this->api->callsTo('POST', $this->checkIns())[$outcome]['body']['credential'] ?? null, 'The code was passed on.');
            $this->assertKeptNowhere($sent);
            $this->assertKeptNowhere($sent, $this->get(self::card()));
        }
        $this->assertCount(count($outcomes), $this->api->callsTo('POST', $this->checkIns()), 'Each outcome was answered.');
        $this->assertNotSame([], $this->log->entries(), 'The refusals were logged, so the log is searched.');
    }

    public function test_the_kits_live_panel_answers_a_sample_code_too_early_with_check_in_and_its_confirmation_by_asking_again(): void
    {
        $this->post('/components/roster/scan', ['credential' => SendScanSample::EARLY.'Sample'], ['Accept' => 'text/html'])->assertRedirect('http://localhost/components/roster');
        $html = (string) $this->get('/components/roster')->assertOk()->getContent();
        $this->assertStringContainsString(e(SendScanSample::EARLY_ANSWER).'<span class="d-block mt-2"><button type="submit" class="btn btn-primary" form="scanEarly" data-testid="scanEarly">Check in</button></span></p>', $html);

        $this->post('/components/roster/scan', ['allowEarly' => '1'])->assertRedirect('http://localhost/components/roster');
        $this->get('/components/roster')->assertOk()->assertSeeText('Scan the code again to check them in.');
    }

    public function test_the_kits_live_panel_answers_any_code_as_the_card_answers_a_code_accepted(): void
    {
        $this->post('/components/roster/scan', ['credential' => self::CODE])->assertStatus(303)->assertRedirect('http://localhost/components/roster');

        $html = (string) $this->get('/components/roster')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<p class="mh-scan__answer mh-scan__answer--accepted" role="status" data-testid="scanPanelAnswer"><svg.*?</svg>\s*<span class="mh-scan__word visually-hidden">Accepted:</span>\s*Sample Person is checked in\.</p>#s', $html);
        $this->assertMatchesRegularExpression('#<form method="post" action="/components/roster/scan" id="scanForm" hidden data-mh-target="'.ShowRosterParts::SCAN.'">#', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/scan\.js\?v=\d+" defer></script>#', $html);
        $this->assertStringNotContainsString(self::CODE, $html);
    }

    public function test_the_decoders_folder_holds_the_file_its_licence_and_what_it_is(): void
    {
        $folder = public_path('assets/vendor/jsqr');
        $files = array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
        sort($files);

        $this->assertSame(['LICENSE', 'README.md', 'jsQR.js'], $files);
        $this->assertStringContainsString('Apache License', (string) file_get_contents($folder.'/LICENSE'));
        $readme = (string) file_get_contents($folder.'/README.md');
        $this->assertStringContainsString('| Version | 1.4.0 |', $readme);
        $this->assertStringContainsString('sha512-dxLob7q65Xg2DvstYkRpkYtmKm2sPJ9oFhrhmudT1dZvNFFTlroai3AWSpLey/w5vMcLBXRgOJsbXpdN9HzU/A==', $readme);
        $this->assertStringContainsString('function jsQR(data, width, height, providedOptions)', (string) file_get_contents($folder.'/jsQR.js'));
    }

    /**
     * Sign a person in who teaches, with their second factor live.
     */
    private function signInTeaching(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * The class, this evening, as listEvents and readEvent answer it to its instructor.
     *
     * @param  bool  $mayTake  Whether the server lets the person take its attendance.
     * @return array<string, mixed>
     */
    private function tonight(bool $mayTake): array
    {
        return C::event(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), [
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => $mayTake, 'maySubmitAttendance' => $mayTake, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false],
            'instructors' => [['id' => A::id('signedIn'), 'etag' => '"r9315c6a02b97ebfaf3bc3093325b4806"', 'name' => 'Sample Member', 'photoUrl' => null]],
        ]);
    }

    /**
     * Script the class's roster: one person registered, none checked in.
     *
     * @param  bool  $mayTake  Whether the server lets the person take its attendance.
     */
    private function scriptRoster(bool $mayTake): void
    {
        $id = A::id(self::CLASS_WORD);
        $this->api->respond('GET', '/api/v1/events/'.$id, 200, $this->tonight($mayTake));
        $this->api->respond('GET', '/api/v1/events/'.$id.'/registrations', 200, A::list([[
            'id' => A::id('amy'),
            'etag' => '"r539e0eed3b0dc2ae0a61e82f3c9cf078"', 'person' => ['id' => A::id('amyP'), 'etag' => '"rd4f1225665b262314df3f0c00415d75a"', 'name' => 'Amy Arrived'], 'state' => 'confirmed', 'toSign' => [], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShowMeetingIds' => [],
        ]]));
        $this->api->respond('GET', '/api/v1/events/'.$id.'/checkIns', 200, A::list([]));
    }

    /**
     * A check-in of the person registered, as checking in answers it.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function checkInResponse(array $fields = []): array
    {
        $at = CarbonImmutable::now('UTC')->setTime(11, 2)->format(C::MOMENT);

        return [
            'id' => A::id('amyC'),
            'etag' => '"r4d5501e908c28504310294f9f4aac6ef"', 'meetingId' => A::id(self::CLASS_WORD.'m0'), 'eventRegistrationId' => A::id('amy'), 'person' => ['id' => A::id('amyP'), 'etag' => '"rd4f1225665b262314df3f0c00415d75a"', 'name' => 'Amy Arrived'],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $at, 'checkedInAt' => $at, 'toSign' => [], 'late' => false, 'leftEarly' => false, 'credentialType' => 'classPass', ...$fields,
        ];
    }

    /**
     * The roster at the class's meeting.
     */
    private static function card(): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/meetings/'.A::id(self::CLASS_WORD.'m0');
    }

    /**
     * The API's path for checking a person in to the class.
     */
    private function checkIns(): string
    {
        return sprintf(self::CHECK_INS, A::id(self::CLASS_WORD));
    }

    /**
     * The code is in no page drawn, no page's headers, no entry of the log, not in the session's entry
     * as stored nor as it stands, and not in the fields flashed back for a form.
     *
     * @param  TestResponse<Response>  ...$pages  The pages drawn.
     */
    private function assertKeptNowhere(TestResponse ...$pages): void
    {
        $stored = $this->storedEntry();
        $this->assertNotSame('', $stored, 'The session\'s entry was written, so it is searched.');
        $this->assertStringContainsString('_token', $stored, 'The entry searched is the session\'s.');
        foreach ($pages as $page) {
            $this->assertStringNotContainsString(self::CODE, (string) $page->getContent());
            $this->assertStringNotContainsString(self::CODE, (string) $page->headers);
        }
        $this->assertStringNotContainsString(self::CODE, $this->logged());
        $this->assertStringNotContainsString(self::CODE, $stored);
        $this->assertStringNotContainsString(self::CODE, serialize($this->app['session.store']->all()));
        $this->assertArrayNotHasKey('credential', $this->app['session.store']->getOldInput());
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
