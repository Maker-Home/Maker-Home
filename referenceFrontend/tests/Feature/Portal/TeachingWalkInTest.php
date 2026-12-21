<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\Portal\TeachingWalkIns;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;
use Tests\Support\PricingLevelAnswers;

/**
 * The session walk-in of the teaching card (docs/design.md EVT-40, POR-12, SEC-18, SEC-19), with the client
 * faked: Walk-in drawn beside Scan, a link that opens the walk-in's page in the modal, where the person may
 * make a code and not where they may not; the offer under a scan answered that the person is not registered;
 * the page making a code as it opens, and drawing the code kept when opened again; New code and its call; the
 * kit's code panel in each of its four states on the page; the line above the roster with one and two people
 * paying; the script on the card and on no other page; a refusal on the page. And the code's secret: in no
 * address, link, visible field, header or log line after each state, drawn only as what the script draws the
 * QR code from, kept in the session only while its code is open, and gone after Close, a new code and a
 * sign-out.
 */
final class TeachingWalkInTest extends PortalTestCase
{
    /** The class the tests open. */
    private const string CLASS_WORD = 'woodClass';

    /** The secret the server gives with a code made. */
    private const string SECRET = 'Wk7Rt2Lp9Qz4Xv6Nb1Hc8Jd3Fs5Gm0Ya2Ue7Ko4Wi9';

    /** The secret of a second code. */
    private const string OTHER_SECRET = 'Zt3Mq8Lw1Pe6Rn4Vx9Kc2Hb7Jd5Fs0Ga3Yu8Oi1Ew6';

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    /** The frontend's log. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->giveClassesReads();
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_walk_in_on_the_card_is_a_link_that_opens_the_walk_ins_page_in_the_modal_and_the_card_draws_no_code(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptCodes([]);

        $html = (string) $this->get(self::card())->assertOk()->getContent();

        $this->assertStringContainsString('<a class="btn btn-outline-primary" href="'.self::page().'" data-mh-modal data-mh-tour-target="addWalkIn walkInCode" data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="addWalkIn">Walk-in</a>', $html);
        $this->assertLessThan(strpos($html, 'data-testid="addWalkIn"'), strpos($html, 'data-testid="scanButton"'), 'Beside Scan, in the bar.');
        $this->assertStringContainsString('data-testid="addWalkIn"', InPlace::part($html, 'cardBar'));
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/walkIn\.js\?v=\d+" defer></script>#', $html, 'The card loads the script its modal\'s page needs.');
        $this->assertStringNotContainsString('data-mh-walk-in-encoder', $html, 'No code panel stands on the card.');
        $this->assertStringNotContainsString('id="walkInNewCode"', $html);
        $this->assertStringNotContainsString('data-testid="codePanel"', $html);
        $this->assertStringNotContainsString('data-testid="walkInPaying"', $html);
        $this->assertSame([], $this->api->callsTo('POST', $this->codesPath()), 'The card makes no code.');
    }

    public function test_walk_in_is_not_drawn_for_a_person_who_does_not_teach_it_nor_once_attendance_is_submitted_and_its_page_makes_nothing_for_them(): void
    {
        $this->signInTeaching();
        $this->scriptClass(['instructors' => [['id' => A::id('otherTeacher'), 'etag' => '"r509a9b13d2645e77ece92ef59fbc5cb4"', 'name' => 'Other Teacher', 'photoUrl' => null]]]);
        $this->scriptCodes([]);

        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="scanButton"', $html, 'They take attendance.');
        $this->assertStringNotContainsString('data-testid="addWalkIn"', $html);
        $page = $this->get(self::page())->assertOk();
        $page->assertSee('data-testid="walkInNotOffered"', false)->assertSeeText(TeachingWalkIns::NOT_OFFERED);
        $this->assertSame([], $this->api->callsTo('POST', $this->codesPath()));

        $this->scriptClass(['attendanceSubmittedAt' => $this->now->format(C::MOMENT)]);
        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="addWalkIn"', $html);
        $this->assertStringNotContainsString('walkIn.js', $html);
    }

    public function test_a_scan_answered_not_registered_offers_add_a_walk_in_under_the_answer_and_no_other_answer_does(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptCodes([]);
        $checkIns = '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns';
        $this->api->respond('POST', $checkIns, 422, ['error' => A::refusal('notRegistered', 'This person is not registered for this class.')['error'] + ['seatFree' => false]]);
        $this->api->respond('POST', $checkIns, 422, ['error' => A::refusal('credentialNotAccepted', 'This code is not known.')['error'] + ['reason' => 'credentialUnknown']]);

        $this->post(self::card().'/scan', ['credential' => 'MHP1.aCodeRead'])->assertRedirect(self::card().'/scan');
        $html = (string) $this->get(self::card().'/scan')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="scanPanelAnswer">.*?This person is not registered for this class\.<span class="d-block mt-2"><a class="btn mh-btn--soft" href="'.preg_quote(self::page(), '#').'" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="scanWalkIn">Add a walk-in</a></span></p>#s', $html, 'A link the modal opens in the same dialog.');

        $this->post(self::card().'/scan', ['credential' => 'MHP1.aCodeRead'])->assertRedirect(self::card().'/scan');
        $html = (string) $this->get(self::card().'/scan')->assertOk()->getContent();
        $this->assertStringContainsString('This code is not known.', $html);
        $this->assertStringNotContainsString('data-testid="scanWalkIn"', $html);
    }

    public function test_the_page_opened_in_the_modal_makes_a_code_with_a_key_of_its_own_and_draws_it_open_with_its_lines_and_buttons_and_stays(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptCodes([]);
        $this->api->respond('POST', $this->codesPath(), 201, $this->code('first', 'open', ['secret' => self::SECRET]));

        $html = (string) $this->get(self::page(), [RespondToModal::HEADER => '1'])->assertOk()->getContent();

        $calls = $this->api->callsTo('POST', $this->codesPath());
        $this->assertCount(1, $calls);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) ($calls[0]['headers']['Idempotency-Key'] ?? ''));
        $this->assertMatchesRegularExpression('#<section class="[^"]*" data-mh-modal-body data-mh-modal-title="Walk-in"[^>]*\sdata-mh-modal-stays data-mh-modal-changes#', $html, 'Its answers stay in the dialog, and its close redraws the card.');
        $this->assertStringContainsString('Woodshop basics', $html);
        $this->assertMatchesRegularExpression('#<div class="mh-code mh-code--open"[^>]*\sid="walkInCodePanel"[^>]*\sdata-mh-reveal#', $html);
        $this->assertStringContainsString('<span data-mh-walk-in-code="'.e($this->url('first', self::SECRET)).'"></span>', $html);
        $this->assertMatchesRegularExpression('#data-mh-walk-in-encoder="/assets/vendor/qrcode-generator/qrcode\.js\?v=\d+"#', $html);
        $this->assertStringContainsString('<noscript>Turn on scripts to show the code.</noscript>', $html);
        $this->assertStringContainsString('<span data-mh-walk-in-failed data-testid="walkInCodeFailed" hidden>The code could not be drawn. Reload the page.</span>', $html);
        $this->assertStringContainsString('<li>They scan this code with their phone.</li>', $html);
        $this->assertStringContainsString('<li>One person, and the people they register with them. The code lasts 10 minutes.</li>', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="walkInNewCode" data-testid="codePanelNewCode">New code</button>', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="walkInClose" data-testid="codePanelClose">Close</button>', $html);
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(self::card(), '#').'/walk-in-codes" id="walkInNewCode">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="idempotencyKey" value="[0-9a-f]{32}">\s*</form>#', $html);
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(self::card(), '#').'/walk-in-code" id="walkInClose">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="_method" value="DELETE">#', $html);

        $this->scriptCodes([$this->code('first', 'open')]);
        $again = (string) $this->get(self::page(), [RespondToModal::HEADER => '1'])->assertOk()->getContent();
        $this->assertCount(1, $this->api->callsTo('POST', $this->codesPath()), 'Opened again, it draws the code kept and makes none.');
        $this->assertStringContainsString('<span data-mh-walk-in-code="'.e($this->url('first', self::SECRET)).'"></span>', $again);
    }

    public function test_new_code_from_the_modal_makes_a_code_with_the_forms_key_and_comes_back_to_the_page_in_the_dialog_and_close_closes_it(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $key = str_repeat('c', 32);
        $this->api->respond('POST', $this->codesPath(), 201, $this->code('first', 'open', ['secret' => self::SECRET]));

        $this->post(self::card().'/walk-in-codes', ['idempotencyKey' => $key], [RespondToModal::HEADER => '1'])
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::page());

        $this->assertSame($key, $this->api->callsTo('POST', $this->codesPath())[0]['headers']['Idempotency-Key'] ?? null);
        $this->scriptCodes([$this->code('first', 'open')]);
        $this->assertStringContainsString('<span data-mh-walk-in-code="'.e($this->url('first', self::SECRET)).'"></span>', (string) $this->get(self::page())->assertOk()->getContent());

        $this->delete(self::card().'/walk-in-code', [], [RespondToModal::HEADER => '1'])
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $this->assertNull(session(TeachingWalkIns::SESSION));
    }

    public function test_the_address_drawn_opens_the_persons_landing_with_the_code_and_its_secret(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $this->scriptCodes([$this->code('first', 'open')]);

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertSame(1, preg_match('#data-mh-walk-in-code="([^"]+)"#', $html, $found));
        $url = html_entity_decode($found[1] ?? '');
        $parts = parse_url($url);
        $this->assertSame('/walk-in', $parts['path'] ?? null);
        parse_str($parts['query'] ?? '', $query);
        $this->assertSame(['code' => A::id('first'), 'secret' => self::SECRET], $query);
    }

    public function test_a_person_paying_takes_the_code_away_and_offers_add_another_walk_in_with_the_line_above_the_roster(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $this->scriptCodes([$this->code('first', 'paying')]);

        $page = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="codePanelStatus"><svg.*?</svg>\s*<span class="mh-code__word visually-hidden">Paying:</span>\s*A person is paying\.</p>#s', $page);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="walkInNewCode" data-testid="codePanelLetIn">Add another walk-in</button>', $page);
        $this->assertStringNotContainsString('data-mh-walk-in-code=', $page);
        $this->assertCount(1, $this->api->callsTo('POST', $this->codesPath()), 'A code paying is drawn, and none is made.');
        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<div class="alert alert-warning mb-0" role="status" data-testid="walkInPaying"><svg.*?</svg>\s*A person is paying\.</div>#s', $html);
        $this->assertLessThan(strpos($html, 'id="cardRoster"'), strpos($html, 'data-testid="walkInPaying"'));
        $this->assertMatchesRegularExpression('#id="cardCodes" data-mh-part\s*>#', $html, 'The codes do not read themselves again.');
    }

    public function test_the_box_that_confirms_submit_attendance_says_where_a_walk_in_is_still_paying(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->travelTo($this->now->setTime(18, 30));
        $other = ['createdBy' => ['id' => A::id('otherTeacher'), 'etag' => '"r509a9b13d2645e77ece92ef59fbc5cb4"', 'name' => 'Other Teacher']];
        $this->scriptCodes([$this->code('first', 'paying', $other)]);

        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<p class="mb-0" id="submitCounts" data-testid="submitCounts">0 checked in, 0 completed, 1 did not come\.<br><span data-testid="submitPaying">A person is still paying\. They won&\#039;t be on this roster if you submit now\.</span></p>#', $html);

        $this->scriptCodes([$this->code('first', 'used', $other)]);
        $this->assertStringNotContainsString('data-testid="submitPaying"', (string) $this->get(self::card())->assertOk()->getContent(), 'Nobody paying, no line.');
    }

    public function test_a_code_used_says_who_is_on_the_roster_once(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $this->scriptCodes([$this->code('first', 'used', ['registrations' => [self::registered('walkReg', 'walkPerson', 'Wanda Walker')]])]);

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<span class="mh-code__word visually-hidden">Used:</span>\s*Wanda Walker is on the roster\. Check them in\.</p>#', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="walkInNewCode" data-testid="codePanelLetIn">Add another walk-in</button>', $html);
        $this->assertCount(1, $this->api->callsTo('POST', $this->codesPath()));
        $this->assertStringNotContainsString('Wanda Walker is on the roster', (string) $this->get(self::page())->assertOk()->getContent(), 'Said once: opened again, the page makes a new code.');
        $this->assertCount(2, $this->api->callsTo('POST', $this->codesPath()));
    }

    public function test_a_code_used_by_a_guardian_and_their_children_names_them(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $this->scriptCodes([$this->code('first', 'used', ['registrations' => [self::registered('walkReg', 'walkPerson', 'Wanda Walker'), self::registered('walkChild', 'walkChildP', 'Willa Walker')]])]);
        $this->assertMatchesRegularExpression('#<span class="mh-code__word visually-hidden">Used:</span>\s*Wanda Walker and Willa Walker are on the roster\. Check them in\.</p>#', (string) $this->get(self::page())->assertOk()->getContent());

        $this->makeCode('second', self::SECRET);
        $this->scriptCodes([$this->code('second', 'used', ['registrations' => [self::registered('walkReg', 'walkPerson', 'Wanda Walker'), self::registered('walkChild', 'walkChildP', 'Willa Walker'), self::registered('walkChild2', 'walkChildQ', 'Wes Walker')]])]);
        $this->assertMatchesRegularExpression('#<span class="mh-code__word visually-hidden">Used:</span>\s*Wanda Walker and 2 more are on the roster\. Check them in\.</p>#', (string) $this->get(self::page())->assertOk()->getContent());
    }

    public function test_a_code_that_ran_out_says_so(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $this->scriptCodes([$this->code('first', 'ended')]);

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<span class="mh-code__word visually-hidden">Ended:</span>\s*The code ran out\. Nobody used it\.</p>#', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="walkInNewCode" data-testid="codePanelNewCode">New code</button>', $html);
        $this->assertStringNotContainsString('data-mh-walk-in-code=', $html);
    }

    public function test_the_line_above_the_roster_counts_everyone_paying(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $other = ['createdBy' => ['id' => A::id('otherTeacher'), 'etag' => '"r509a9b13d2645e77ece92ef59fbc5cb4"', 'name' => 'Other Teacher']];
        $this->scriptCodes([$this->code('second', 'paying', $other), $this->code('first', 'paying', $other), $this->code('old', 'used', $other)]);

        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="walkInPaying"><svg.*?</svg>\s*2 people are paying\.</div>#s', $html);
        $this->assertStringNotContainsString('data-testid="codePanel"', $html, 'None of them is this person\'s.');
        $this->assertMatchesRegularExpression('#id="cardCodes" data-mh-part\s*>#', $html, 'The codes do not read themselves again.');
    }

    public function test_no_other_page_carries_the_script_or_the_encoders_address(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([$this->classResponse()]));

        foreach (['/portal', '/portal/teaching'] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('<script src="/assets/', $html, $url.' draws its scripts.');
            $this->assertStringNotContainsString('walkIn.js', $html, $url);
            $this->assertStringNotContainsString('data-mh-walk-in-encoder', $html, $url);
        }
    }

    public function test_a_refused_code_is_shown_by_the_walk_in_in_the_servers_words(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptCodes([]);
        $this->api->respond('POST', $this->codesPath(), 409, A::refusal('attendanceSubmitted', 'You can\'t add a walk-in once attendance is submitted.'));

        $this->post(self::card().'/walk-in-codes', ['idempotencyKey' => str_repeat('d', 32)])->assertRedirect(self::page());

        $page = $this->get(self::page())->assertOk();
        $page->assertSee('data-mh-modal-refusal', false)->assertSeeText('You can\'t add a walk-in once attendance is submitted.');
        $this->assertCount(1, $this->api->callsTo('POST', $this->codesPath()), 'Drawn with the refusal of New code, the page makes no code.');
        $this->assertNull(session(TeachingWalkIns::SESSION));

        $this->api->respond('POST', $this->codesPath(), 409, A::refusal('attendanceSubmitted', 'You can\'t add a walk-in once attendance is submitted.'));
        $this->get(self::page())->assertOk()->assertSee('data-mh-modal-refusal', false)->assertSeeText('You can\'t add a walk-in once attendance is submitted.');
        $this->assertNull(session(TeachingWalkIns::SESSION), 'The code the page asked for is refused in the server\'s words.');
    }

    public function test_the_secret_is_in_no_address_link_field_header_or_log_line_in_each_state_and_kept_only_while_its_code_is_open(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $made = $this->makeCode('first', self::SECRET);
        $this->assertKeptNowhere(self::SECRET, $made);
        $this->assertSame(self::SECRET, session(TeachingWalkIns::SESSION)[A::id(self::CLASS_WORD)]['secret'] ?? null, 'Kept while open.');

        $this->scriptCodes([$this->code('first', 'open')]);
        $this->assertDrawnOnlyForTheCode(self::SECRET, $this->get(self::page())->assertOk());
        $this->assertDrawnOnlyForTheCode(self::SECRET, $this->get(self::page())->assertOk(), 'After a reload, still drawn.');
        $this->assertKeptNowhere(self::SECRET, $this->get(self::card())->assertOk());

        // A code the page would make in place of one forgotten is refused, so no other secret is drawn.
        $this->api->fallback('POST', $this->codesPath(), 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));
        foreach (['paying', 'open', 'used'] as $state) {
            $this->scriptCodes([$this->code('first', $state)]);
            $page = $this->get(self::page())->assertOk();
            $this->assertKeptNowhere(self::SECRET, $page);
            $this->assertStringNotContainsString(self::SECRET, serialize(session(TeachingWalkIns::SESSION)), 'Forgotten once not open: '.$state);
        }

        $this->makeCode('second', self::OTHER_SECRET);
        $this->scriptCodes([$this->code('second', 'ended'), $this->code('first', 'used')]);
        $this->assertKeptNowhere(self::OTHER_SECRET, $this->get(self::page())->assertOk());
        $this->assertNull(session(TeachingWalkIns::SESSION));

        $this->makeCode('third', self::SECRET);
        $this->scriptCodes([$this->code('third', 'open')]);
        $this->api->respond('POST', $this->codesPath(), 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));
        $this->post(self::card().'/walk-in-codes', ['idempotencyKey' => str_repeat('e', 32)])->assertRedirect(self::page());
        $this->assertDrawnOnlyForTheCode(self::SECRET, $this->get(self::page())->assertOk(), 'A refused new code leaves the open one.');
        $this->assertNotSame([], $this->log->entries(), 'The refusal was logged, so the log is searched.');
    }

    public function test_a_kept_code_the_list_names_as_another_persons_draws_no_panel_and_is_forgotten(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $this->scriptCodes([$this->code('first', 'open', ['createdBy' => ['id' => A::id('otherTeacher'), 'etag' => '"r509a9b13d2645e77ece92ef59fbc5cb4"', 'name' => 'Other Teacher']])]);
        $this->api->fallback('POST', $this->codesPath(), 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));

        $page = $this->get(self::page())->assertOk();

        $page->assertDontSee('data-testid="codePanel"', false);
        $this->assertKeptNowhere(self::SECRET, $page);
        $this->assertNull(session(TeachingWalkIns::SESSION));
    }

    public function test_the_secret_is_dropped_once_its_code_runs_out_on_the_teaching_page_and_on_the_card_of_a_class_submitted(): void
    {
        $this->signInTeaching();
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([$this->classResponse()]));
        $this->scriptClass(['attendanceSubmittedAt' => $this->now->format(C::MOMENT)]);
        $this->makeCode('first', self::SECRET);
        $this->travelTo($this->now->addMinutes(10)->subSecond());
        $this->get('/portal/teaching')->assertOk();
        $this->assertSame(self::SECRET, session(TeachingWalkIns::SESSION)[A::id(self::CLASS_WORD)]['secret'] ?? null, 'Kept until its code runs out.');

        $this->travelTo($this->now->addMinutes(10));
        $this->get('/portal/teaching')->assertOk();

        $this->assertStringNotContainsString(self::SECRET, serialize(session(TeachingWalkIns::SESSION)), 'Dropped on the list of classes.');
        $this->makeCode('second', self::OTHER_SECRET);
        $this->travelTo($this->now->addMinutes(11));
        $this->get(self::card())->assertOk();
        $this->assertStringNotContainsString(self::OTHER_SECRET, serialize(session(TeachingWalkIns::SESSION)), 'Dropped on the card of a class submitted.');
    }

    public function test_close_and_a_new_code_forget_the_secret(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $newCode = $this->makeCode('second', self::OTHER_SECRET);
        $this->assertKeptNowhere(self::SECRET, $newCode);
        $this->scriptCodes([$this->code('second', 'open'), $this->code('first', 'open')]);
        $this->assertDrawnOnlyForTheCode(self::OTHER_SECRET, $this->get(self::page())->assertOk());
        $this->assertKeptNowhere(self::SECRET, $this->get(self::page())->assertOk());

        $closed = $this->delete(self::card().'/walk-in-code')->assertStatus(303)->assertRedirect(self::card());

        $this->assertKeptNowhere(self::OTHER_SECRET, $closed, $this->get(self::card())->assertOk());
        $this->assertNull(session(TeachingWalkIns::SESSION));
    }

    public function test_a_sign_out_forgets_the_secret(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->signInSessionId, 204);
        $this->api->respond('POST', '/api/v1/frontendSignIns/signOuts', 204);

        $out = $this->post('/sign-out')->assertRedirect();

        $this->assertKeptNowhere(self::SECRET, $out);
        $this->assertNull(session(TeachingWalkIns::SESSION));
    }

    /**
     * Sign a person in who teaches, with their second factor live.
     */
    private function signInTeaching(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * The class, this evening, as readSession answers it to the person who teaches it.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function classResponse(array $fields = []): array
    {
        return C::session(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), [
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false],
            'instructors' => [['id' => $this->personId, 'etag' => '"r1b48ade8a65f7503af042fc69cc6c2db"', 'name' => 'Sample Member', 'photoUrl' => null]],
            ...$fields,
        ]);
    }

    /**
     * Script the class and its roster, one person registered.
     *
     * @param  array<string, mixed>  $fields  The class's fields in place of the defaults.
     */
    private function scriptClass(array $fields = []): void
    {
        $id = A::id(self::CLASS_WORD);
        $this->api->fallback('GET', '/api/v1/sessions/'.$id, 200, $this->classResponse($fields));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/registrations', 200, A::list([[
            'id' => A::id('amy'),
            'etag' => '"r38057fbb94a09ea3168885c944b4d910"', 'person' => ['id' => A::id('amyP'), 'etag' => '"rcb90c3b336c72c662f768530fd3d3550"', 'name' => 'Amy Arrived'], 'state' => 'confirmed', 'toSign' => [], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false,
        ]]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/checkIns', 200, A::list([]));
    }

    /**
     * A registration made with a code, as the list of a session's codes names it.
     *
     * @param  string  $word  The registration's id word.
     * @param  string  $personWord  The person's id word.
     * @param  string  $name  The person's name.
     * @return array<string, mixed>
     */
    private static function registered(string $word, string $personWord, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r00000000000000000000000000000000"', 'person' => ['id' => A::id($personWord), 'etag' => '"r00000000000000000000000000000000"', 'name' => $name]];
    }

    /**
     * Script the session's codes, newest first, for every read from now on.
     *
     * @param  list<array<string, mixed>>  $codes  The codes.
     */
    private function scriptCodes(array $codes): void
    {
        $this->api->fallback('GET', $this->codesPath(), 200, A::list($codes));
    }

    /**
     * Press Add a walk-in, answered with a code made with this secret.
     *
     * @param  string  $word  The code's id word.
     * @param  string  $secret  Its secret.
     * @return TestResponse<Response>
     */
    private function makeCode(string $word, string $secret): TestResponse
    {
        $this->api->fallback('POST', $this->codesPath(), 201, $this->code($word, 'open', ['secret' => $secret]));

        return $this->post(self::card().'/walk-in-codes', ['idempotencyKey' => bin2hex(random_bytes(16))])->assertStatus(303)->assertRedirect(self::page());
    }

    /**
     * A code of the class as the server answers it, made by the signed-in person.
     *
     * @param  string  $word  The code's id word.
     * @param  string  $status  Where it stands.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function code(string $word, string $status, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r82792ccefb06fd15b3b05370ddb60608"', 'sessionId' => A::id(self::CLASS_WORD), 'createdAt' => $this->now->format(C::MOMENT),
            'expiresAt' => $this->now->addMinutes(10)->format(C::MOMENT), 'status' => $status,
            'createdBy' => ['id' => $this->personId, 'etag' => '"r1b48ade8a65f7503af042fc69cc6c2db"', 'name' => 'Sample Member'], ...$fields,
        ];
    }

    /**
     * The address a code opens on the person's phone.
     *
     * @param  string  $word  The code's id word.
     * @param  string  $secret  Its secret.
     */
    private function url(string $word, string $secret): string
    {
        return 'http://localhost/walk-in?code='.A::id($word).'&secret='.$secret;
    }

    /**
     * The API's path for the class's codes.
     */
    private function codesPath(): string
    {
        return '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/walkInCodes';
    }

    /**
     * The roster.
     */
    private static function card(): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD);
    }

    /**
     * The walk-in's page, which the card's Walk-in opens in the modal.
     */
    private static function page(): string
    {
        return self::card().'/walk-in';
    }

    /**
     * The secret is on the page once, as the address the script draws the code from, and the page with
     * that one attribute taken out holds it nowhere: in no link, field, text or header.
     *
     * @param  string  $secret  The secret.
     * @param  TestResponse<Response>  $page  The card.
     * @param  string  $message  What the check is of.
     */
    private function assertDrawnOnlyForTheCode(string $secret, TestResponse $page, string $message = ''): void
    {
        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, $secret), $message);
        $this->assertSame(1, preg_match('#<span data-mh-walk-in-code="[^"]*secret='.preg_quote($secret, '#').'"></span>#', $html), $message);
        $without = (string) preg_replace('#<span data-mh-walk-in-code="[^"]*"></span>#', '', $html);
        $page->setContent($without);
        $this->assertKeptNowhere($secret, $page);
    }

    /**
     * The secret is in no page drawn or its headers (so in no address, link, visible field or Location),
     * no entry of the log, and not in the fields flashed back for a form.
     *
     * @param  string  $secret  The secret.
     * @param  TestResponse<Response>  ...$pages  The pages drawn.
     */
    private function assertKeptNowhere(string $secret, TestResponse ...$pages): void
    {
        foreach ($pages as $page) {
            $this->assertStringNotContainsString($secret, (string) $page->getContent());
            $this->assertStringNotContainsString($secret, (string) $page->headers);
        }
        $this->assertStringNotContainsString($secret, $this->logged());
        $this->assertStringNotContainsString($secret, serialize($this->app['session.store']->getOldInput()));
        $this->assertStringNotContainsString($secret, serialize(Arr::except($this->app['session.store']->all(), [TeachingWalkIns::SESSION])), 'Under no other session key.');
        $this->assertStringNotContainsString($secret, $this->storedEntryOutsideTheCodes());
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
     * The session's entry as it was written to its store, decrypted, with the codes' own key taken out:
     * the store is encrypted, and a secret is in no other part of it.
     */
    private function storedEntryOutsideTheCodes(): string
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $stored = $session->getHandler()->read($session->getId());
        if ($stored === false || $stored === '') {
            return '';
        }
        $entry = $session->getEncrypter()->decrypt($stored);
        $this->assertIsString($entry);
        $data = unserialize($entry, ['allowed_classes' => false]);
        if (is_array($data)) {
            Arr::forget($data, TeachingWalkIns::SESSION);

            return serialize($data);
        }

        return $entry;
    }
}
