<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\Portal\TeachingSignatureRequests;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;
use Tests\Support\PricingLevelAnswers;

/**
 * Show code to sign and Email the link on the teaching card (docs/design.md AGR-6, POR-12), with the
 * client faked: the waiting row's link, which opens the page of the code in the modal, and its line before a
 * link is sent, once one is, and once one went to an address typed; the page making a code as it opens, and
 * drawing the code kept when opened again, the kit's code panel open, signed and ended, New code and Close;
 * a registration not on the roster not found; Email the link on the person's sheet with the address on record and the guardian's line, Send's
 * body, the sentence after it, and a refusal back at the field or at the top of the sheet; both drawn
 * disabled without the permission and left out once attendance is submitted. And the code's secret: drawn only as what the
 * script draws the QR code from, in no log line, and gone from the session after Close.
 */
final class TeachingSignatureRequestsTest extends PortalTestCase
{
    /** The class the tests open. */
    private const string CLASS_WORD = 'signClass';

    /** The secret the server gives with a code made. */
    private const string SECRET = 'Sg7Rt2Lp9Qz4Xv6Nb1Hc8Jd3Fs5Gm0Ya2Ue7Ko4Wi9';

    /** The secret of a second code. */
    private const string OTHER_SECRET = 'Sz3Mq8Lw1Pe6Rn4Vx9Kc2Hb7Jd5Fs0Ga3Yu8Oi1Ew6';

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    /** The frontend's log. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_the_waiting_row_has_show_code_to_sign_and_its_line_says_where_the_newest_link_went(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptRequests([]);

        $row = $this->waitingRow();
        $this->assertStringContainsString('<a class="btn btn-primary" href="'.e($this->codePage('liability')).'" data-mh-modal data-mh-tour-target="signingCode" data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowSigningCode">Show code<span class="visually-hidden"> for Zed Waiting</span></a>', $row, 'A link that opens the page of the code in the modal.');
        $this->assertStringNotContainsString('<form', $row);
        $this->assertStringContainsString('data-testid="rosterRowHint">Ask them to sign it on their phone.</span>', $row);

        $this->scriptRequests([
            $this->request('newest', 'ended', ['delivery' => 'email', 'addressHint' => 'z•••@e•••.org', 'createdAt' => $this->now->setTime(9, 58)->format(C::MOMENT)]),
            $this->request('older', 'ended', ['delivery' => 'email', 'addressHint' => 'o•••@e•••.org', 'createdAt' => $this->now->setTime(9, 40)->format(C::MOMENT)]),
        ]);
        $this->assertStringContainsString('data-testid="rosterRowHint">Link sent to z•••@e•••.org at 9:58</span>', $this->waitingRow());

        $this->scriptRequests([$this->request('typed', 'ended', ['etag' => '"r3a5517f46d41dae72b91cf4fb9cfaa48"', 'delivery' => 'email', 'addressHint' => 't•••@e•••.org', 'addressTyped' => true, 'createdAt' => $this->now->setTime(10, 5)->format(C::MOMENT)])]);
        $this->assertStringContainsString('data-testid="rosterRowHint">Link sent to the address you typed at 10:05</span>', $this->waitingRow());
    }

    public function test_the_waiting_rows_line_says_who_still_signs_each_document_as_the_registration_answers_it(): void
    {
        $this->signInTeaching();
        $this->scriptRequests([]);
        $lines = [];
        $minor = ['person', 'guardian'];
        foreach ([[['guardian'], $minor], [['person', 'guardian'], $minor], [['person'], $minor], [['person'], ['person']]] as [$stillToSign, $signers]) {
            $this->scriptClass(['toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => $stillToSign, 'signers' => $signers]]]);
            $lines[] = $this->waitingRow();
        }

        $this->assertStringContainsString('Waiting for a signature: Liability agreement (a parent or guardian still signs)</span>', $lines[0]);
        $this->assertStringContainsString('Waiting for a signature: Liability agreement (Zed Waiting and a parent or guardian still sign)</span>', $lines[1]);
        $this->assertStringContainsString('Waiting for a signature: Liability agreement (Zed Waiting still signs)</span>', $lines[2], 'A minor whose parent or guardian has signed still signs their own part.');
        $this->assertMatchesRegularExpression('#mh-roster__mark--waiting">.*?</svg>\s*Waiting for a signature: Liability agreement</span>#s', $lines[3], 'An adult\'s line names no one.');
    }

    public function test_the_code_page_opened_in_the_modal_makes_a_code_for_the_document_with_a_key_of_its_own_and_draws_it_open(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptRequests([]);
        $this->api->respond('POST', $this->createPath(), 201, $this->request('first', 'open', ['secret' => self::SECRET]));

        $html = (string) $this->get($this->codePage('liability'), [RespondToModal::HEADER => '1'])->assertOk()->getContent();

        $calls = $this->api->callsTo('POST', $this->createPath());
        $this->assertCount(1, $calls);
        $this->assertSame(['delivery' => 'code', 'documentId' => A::id('liability')], $calls[0]['body']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) ($calls[0]['headers']['Idempotency-Key'] ?? ''));
        $this->assertMatchesRegularExpression('#<section class="[^"]*" data-mh-modal-body data-mh-modal-title="Code to sign for Zed Waiting"[^>]*\sdata-mh-modal-stays data-mh-modal-changes#', $html, 'Titled for the person; New code is drawn in the dialog, and its close redraws the roster.');
        $this->assertMatchesRegularExpression('#\sid="signingCodePanel"[^>]*\sdata-mh-reveal#', $html);
        $this->assertStringContainsString('<span data-mh-walk-in-code="'.e('http://localhost/sign?request='.A::id('first').'&secret='.self::SECRET).'"></span>', $html);
        $this->assertSeeInOrderIn($html, [
            '<li>They scan this code with their phone.</li>', '<li>They read Liability agreement and sign it there.</li>', '<li>Once signed, they&#039;re checked in.</li>',
            '<li>For Zed Waiting only. The code lasts 10 minutes.</li>',
            '<button type="submit" class="btn btn-outline-primary" form="signingNewCode" data-testid="signingCodePanelNewCode">New code</button>',
            '<button type="submit" class="btn btn-outline-primary" form="signingClose" data-testid="signingCodePanelClose">Close</button>',
        ]);
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote($this->requestsAt(), '#').'" id="signingNewCode">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="delivery" value="code">\s*<input type="hidden" name="idempotencyKey" value="[0-9a-f]{32}">\s*<input type="hidden" name="documentId" value="'.A::id('liability').'">#', $html);
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(self::card(), '#').'/signing-code" id="signingClose">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="_method" value="DELETE">#', $html);
        $this->assertSame(1, substr_count($html, self::SECRET), 'Drawn once, for the code alone.');
        $this->assertStringNotContainsString(self::SECRET, $this->logged());

        $this->scriptRequests([$this->request('first', 'open')]);
        $this->assertStringContainsString('secret='.self::SECRET, (string) $this->get($this->codePage('liability'))->assertOk()->getContent());
        $this->assertCount(1, $this->api->callsTo('POST', $this->createPath()), 'Opened again, it draws the code kept and makes none.');
        $card = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertStringNotContainsString('id="signingPanel"', $card, 'The card draws no code.');
        $this->assertStringNotContainsString(self::SECRET, $card);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/walkIn\.js\?v=\d+" defer></script>#', $card, 'The card loads the script its modal\'s page needs.');
    }

    public function test_new_code_from_the_modal_comes_back_to_the_code_page_in_the_dialog_and_close_closes_it(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $key = str_repeat('c', 32);
        $this->api->respond('POST', $this->createPath(), 201, $this->request('first', 'open', ['secret' => self::SECRET]));

        $this->post($this->requestsAt(), ['delivery' => 'code', 'documentId' => A::id('liability'), 'idempotencyKey' => $key], [RespondToModal::HEADER => '1'])
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $this->codePage('liability'));

        $this->assertSame($key, $this->api->callsTo('POST', $this->createPath())[0]['headers']['Idempotency-Key'] ?? null);
        $this->delete(self::card().'/signing-code', [], [RespondToModal::HEADER => '1'])->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $this->assertNull(session(TeachingSignatureRequests::SESSION));
    }

    public function test_the_code_page_of_a_registration_not_on_the_roster_is_not_found_and_one_with_nothing_left_says_so(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptRequests([]);

        $this->get(self::person('someoneElse').'/signing-code')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('POST', $this->createPath()));

        $this->scriptClass(['toSign' => []]);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns', 200, A::list([]));
        $this->get(self::person('zed').'/signing-code')->assertOk()->assertSee('data-testid="signingNothingLeft"', false)->assertSeeText('Zed Waiting has nothing left to sign.');
        $this->assertSame([], $this->api->callsTo('POST', $this->createPath()));
    }

    public function test_email_the_link_from_the_sheet_closes_it_into_the_row_saying_where_the_link_went(): void
    {
        $this->signInTeaching();
        $this->scriptClass(['emailHint' => 'z•••@e•••.org']);
        $this->api->respond('POST', $this->createPath(), 201, $this->request('mail', 'open', ['delivery' => 'email', 'addressHint' => 'z•••@e•••.org']));

        $this->call('POST', $this->requestsAt(), ['delivery' => 'email', 'email' => '', 'idempotencyKey' => str_repeat('d', 32), 'fromSheet' => '1'], [], [], InPlace::fromModal(self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $this->scriptRequests([$this->request('mail', 'open', ['delivery' => 'email', 'addressHint' => 'z•••@e•••.org'])]);
        $html = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="rosterRowHint">Link sent to z•••@e•••\.org at#', InPlace::part($html, 'cardRoster'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.TeachingSignatureRequests::SENT.'</div>', $html);
    }

    public function test_the_panel_says_once_that_the_person_signed_or_that_the_code_ran_out(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $this->scriptClass(['toSign' => []]);
        $this->scriptRequests([$this->request('first', 'signed')]);

        $html = (string) $this->get($this->codePage())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<span class="mh-code__word visually-hidden">Used:</span>\s*Zed Waiting signed and is checked in\.</p>#', $html);
        $this->assertStringNotContainsString(self::SECRET, $html);
        $this->assertStringNotContainsString('data-testid="signingCodePanel"', (string) $this->get($this->codePage())->assertOk()->getContent(), 'Said once.');

        $this->scriptClass();
        $this->makeCode('second', self::OTHER_SECRET);
        $this->scriptRequests([$this->request('second', 'ended')]);
        $ended = (string) $this->get($this->codePage())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<span class="mh-code__word visually-hidden">Ended:</span>\s*The code ran out\. Zed Waiting hasn&\#039;t signed\.</p>#', $ended);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="signingNewCode" data-testid="signingCodePanelNewCode">New code</button>', $ended, 'While they still wait, New code is offered.');
        $this->assertNull(session(TeachingSignatureRequests::SESSION));
    }

    public function test_new_code_keeps_the_newer_code_and_close_forgets_it_calling_nothing(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('first', self::SECRET);
        $this->makeCode('second', self::OTHER_SECRET);
        $this->scriptRequests([$this->request('second', 'open'), $this->request('first', 'ended')]);

        $html = (string) $this->get($this->codePage())->assertOk()->getContent();
        $this->assertStringContainsString('secret='.self::OTHER_SECRET, $html);
        $this->assertStringNotContainsString(self::SECRET, serialize(session(TeachingSignatureRequests::SESSION)));

        $calls = count($this->api->calls);
        $this->delete(self::card().'/signing-code')->assertStatus(303)->assertRedirect(self::card());
        $this->assertCount($calls, $this->api->calls, 'Close calls nothing.');
        $this->assertNull(session(TeachingSignatureRequests::SESSION));
        $this->assertStringNotContainsString('data-testid="signingCodePanel"', (string) $this->get(self::card())->assertOk()->getContent());
    }

    public function test_the_sheet_offers_email_the_link_with_the_address_on_record_and_the_guardians_line(): void
    {
        $this->signInTeaching();
        $cases = [
            [['emailHint' => 'z•••@e•••.org'], 'Send to z•••@e•••.org', null, 'Or another email address'],
            [['emailHint' => 'z•••@e•••.org', 'guardianOnRecord' => true], 'Send to z•••@e•••.org', 'Their parent or guardian on record gets it too.', 'Or another email address'],
            [['guardianOnRecord' => true], null, 'It goes to their parent or guardian on record.', 'Or another email address'],
            [[], null, null, 'Email address'],
        ];
        foreach ($cases as [$fields, $hint, $guardian, $label]) {
            $this->scriptClass($fields);
            $sheet = (string) $this->get(self::person('zed'))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote($this->requestsAt(), '#').'" class="mb-3" data-testid="rosterSheetEmailLink">#', $sheet);
            $this->assertSeeInOrderIn($sheet, ['Email the link', '<input type="hidden" name="delivery" value="email">', 'name="fromSheet" value="1"', '>'.$label.'</label>', 'name="email"', 'Send</button>', 'Undo arrival</button>']);
            $hint === null ? $this->assertStringNotContainsString('Send to ', $sheet) : $this->assertStringContainsString('>'.$hint.'</p>', $sheet);
            $guardian === null ? $this->assertStringNotContainsString('rosterSheetEmailGuardian', $sheet) : $this->assertStringContainsString('>'.$guardian.'</p>', $sheet);
        }
    }

    public function test_send_emails_the_link_to_the_address_typed_with_the_forms_key_and_the_card_says_it_was_sent(): void
    {
        $this->signInTeaching();
        $this->scriptClass(['emailHint' => 'z•••@e•••.org']);
        $this->scriptRequests([]);
        $key = str_repeat('d', 32);
        $this->api->respond('POST', $this->createPath(), 201, $this->request('mail', 'open', ['delivery' => 'email', 'addressHint' => 't•••@e•••.org', 'addressTyped' => true]));
        $this->api->respond('POST', $this->createPath(), 201, $this->request('mail2', 'open', ['delivery' => 'email', 'addressHint' => 'z•••@e•••.org']));

        $this->post($this->requestsAt(), ['delivery' => 'email', 'email' => 'typed@example.org', 'idempotencyKey' => $key, 'fromSheet' => '1'])->assertStatus(303)->assertRedirect(self::card());
        $this->get(self::card())->assertOk()->assertSee('data-testid="done"', false)->assertSeeText('Link sent');
        $this->post($this->requestsAt(), ['delivery' => 'email', 'email' => '', 'idempotencyKey' => str_repeat('e', 32), 'fromSheet' => '1'])->assertRedirect(self::card());

        $calls = $this->api->callsTo('POST', $this->createPath());
        $this->assertSame(['delivery' => 'email', 'email' => 'typed@example.org'], $calls[0]['body']);
        $this->assertSame($key, $calls[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(['delivery' => 'email'], $calls[1]['body'], 'Nothing typed, the address on record.');
    }

    public function test_a_refusal_of_send_comes_back_to_the_sheet_at_the_field_with_what_was_typed_or_at_its_top(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptRequests([]);
        $this->api->respond('POST', $this->createPath(), 422, A::refusal('emailNeeded', 'There\'s no email address on record for Zed Waiting. Type one.', ['email' => 'There\'s no email address on record for Zed Waiting. Type one.']));
        $this->api->respond('POST', $this->createPath(), 429, A::refusal('overLimit', 'You\'ve sent this person the link 3 times. Show them the code instead.'));

        $this->post($this->requestsAt(), ['delivery' => 'email', 'email' => 'not-an-address', 'idempotencyKey' => str_repeat('f', 32), 'fromSheet' => '1'])->assertRedirect(self::person('zed'));
        $sheet = (string) $this->get(self::person('zed'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<input type="email" class="form-control is-invalid" id="rosterSheetEmail" name="email"\s*value="not-an-address"#', $sheet);
        $this->assertStringContainsString('-error">There&#039;s no email address on record for Zed Waiting. Type one.</div>', $sheet);
        $this->assertStringNotContainsString('data-testid="rosterSheetRefused"', $sheet, 'Said at the field alone.');

        $this->post($this->requestsAt(), ['delivery' => 'email', 'idempotencyKey' => str_repeat('a', 32), 'fromSheet' => '1'])->assertRedirect(self::person('zed'));
        $sheet = (string) $this->get(self::person('zed'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="rosterSheetRefused">.*You&\#039;ve sent this person the link 3 times\. Show them the code instead\.#s', $sheet);
        $this->assertStringNotContainsString('is-invalid', $sheet);
    }

    public function test_without_the_permission_both_are_drawn_disabled_and_once_attendance_is_submitted_both_are_left_out(): void
    {
        $this->signInTeaching();
        $this->scriptClass([], ['yours' => [...$this->classResponse()['yours'], 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]]);
        $this->scriptRequests([]);

        $row = $this->waitingRow();
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" disabled title="You do not have permission for this." data-testid="rosterRowSigningCode">Show code<span class="visually-hidden">, You do not have permission for this.</span></button>', $row);
        $this->assertStringNotContainsString('<form', $row);
        $this->get($this->codePage('liability'))->assertOk()->assertSee('data-testid="signingNotPermitted"', false);
        $this->assertSame([], $this->api->callsTo('POST', $this->createPath()), 'Its page asks no code.');
        $sheet = (string) $this->get(self::person('zed'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#name="email"\s*value="" autocomplete="off" inputmode="email"\s*disabled#', $sheet);
        $this->assertStringContainsString('disabled title="You do not have permission for this." data-testid="rosterSheetEmailSend">Send<span class="visually-hidden">, You do not have permission for this.</span></button>', $sheet);

        $this->scriptClass([], ['attendanceSubmittedAt' => $this->now->format(C::MOMENT)]);
        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertStringNotContainsString('Show code', $html);
        $this->assertStringNotContainsString('id="signingPanel"', $html);
        $this->assertStringNotContainsString('Email the link', (string) $this->get(self::person('zed'))->assertOk()->getContent());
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
            'instructors' => [['id' => $this->personId, 'etag' => '"r7ee0a2efd63f4d629285c97271f219f5"', 'name' => 'Sample Member', 'photoUrl' => null]],
            ...$fields,
        ]);
    }

    /**
     * Script the class and its roster: Zed, who arrived and waits to sign the class's one agreement.
     *
     * @param  array<string, mixed>  $registrant  Zed's registration's fields in place of the defaults.
     * @param  array<string, mixed>  $fields  The class's fields in place of the defaults.
     */
    private function scriptClass(array $registrant = [], array $fields = []): void
    {
        $id = A::id(self::CLASS_WORD);
        $this->api->fallback('GET', '/api/v1/sessions/'.$id, 200, $this->classResponse($fields));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/registrations', 200, A::list([[
            'id' => A::id('zed'),
            'etag' => '"r5990c168679d5dcfe1044a27c7212f20"', 'person' => ['id' => A::id('zedP'), 'etag' => '"rddb51a62111df2f32c7992db10111f2e"', 'name' => 'Zed Waiting'], 'state' => 'confirmed', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false, ...$registrant,
        ]]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/checkIns', 200, A::list([[
            'id' => A::id('zedC'),
            'etag' => '"r0d3543d18102a771292b3afe65c2d4a2"', 'registrationId' => A::id('zed'), 'person' => ['id' => A::id('zedP'), 'etag' => '"rddb51a62111df2f32c7992db10111f2e"', 'name' => 'Zed Waiting'],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $this->now->format(C::MOMENT), 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]], 'late' => false, 'leftEarly' => false, 'credentialType' => null,
        ]]));
    }

    /**
     * Script the class's signature requests, newest first, for every read from now on.
     *
     * @param  list<array<string, mixed>>  $requests  The requests.
     */
    private function scriptRequests(array $requests): void
    {
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/signatureRequests', 200, A::list($requests));
    }

    /**
     * Press Show code to sign, answered with a code made with this secret.
     *
     * @param  string  $word  The request's id word.
     * @param  string  $secret  Its secret.
     */
    private function makeCode(string $word, string $secret): void
    {
        $this->api->fallback('POST', $this->createPath(), 201, $this->request($word, 'open', ['secret' => $secret]));
        $this->post($this->requestsAt(), ['delivery' => 'code', 'idempotencyKey' => bin2hex(random_bytes(16))])->assertStatus(303)->assertRedirect($this->codePage());
    }

    /**
     * The page of Zed's code to sign, asking a document where one is named.
     *
     * @param  ?string  $documentWord  The document's id word; null for none.
     */
    private function codePage(?string $documentWord = null): string
    {
        return self::person('zed').'/signing-code'.($documentWord === null ? '' : '?documentId='.A::id($documentWord));
    }

    /**
     * A signature request for Zed as the server answers it to a reader of the roster, a code made by the
     * signed-in person unless the fields say otherwise.
     *
     * @param  string  $word  The request's id word.
     * @param  string  $status  Where it stands.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function request(string $word, string $status, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"re4ab574e544cd0688b99d4f43a347e40"', 'status' => $status, 'expiresAt' => $this->now->addMinutes(10)->format(C::MOMENT),
            'agreement' => ['documentId' => A::id('liability'), 'versionNumber' => 1, 'title' => 'Liability agreement', 'body' => "You take part at your own risk.\n", 'bodyFormat' => 'plain', 'pdf' => null, 'files' => []], 'place' => null, 'forName' => 'Zed Waiting', 'stillToSign' => ['person'], 'signers' => ['person'],
            'session' => ['id' => A::id(self::CLASS_WORD), 'etag' => '"rf663c5f0090a15c1fe0052d024119071"', 'title' => 'Woodshop basics', 'startsAt' => $this->now->setTime(18, 0)->format(C::MOMENT), 'toSign' => []],
            'checkInId' => A::id('zedC'), 'delivery' => 'code', 'createdBy' => ['id' => $this->personId, 'etag' => '"r7ee0a2efd63f4d629285c97271f219f5"', 'name' => 'Sample Member'],
            'createdAt' => $this->now->format(C::MOMENT), 'addressHint' => null, 'addressTyped' => false, 'signedAt' => null, ...$fields,
        ];
    }

    /**
     * Zed's row on the card.
     */
    private function waitingRow(): string
    {
        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<li class="mh-roster__row mh-roster__row--waiting".*?</li>#s', $html, $found));

        return $found[0] ?? '';
    }

    /**
     * Assert that the markup holds each text, in order, as it is written.
     *
     * @param  string  $html  The page or part.
     * @param  list<string>  $texts  The texts, in the order they must stand.
     */
    private function assertSeeInOrderIn(string $html, array $texts): void
    {
        $from = 0;
        foreach ($texts as $text) {
            $at = strpos($html, $text, $from);
            $this->assertNotFalse($at, 'The markup holds "'.$text.'" after what came before it.');
            $from = $at + strlen($text);
        }
    }

    /**
     * Every entry of the log as text.
     */
    private function logged(): string
    {
        $text = '';
        foreach ($this->log->entries() as $entry) {
            $text .= $entry['message']."\n".print_r($entry['context'], true);
        }

        return $text;
    }

    /**
     * The API's path that makes a request for Zed's check-in.
     */
    private function createPath(): string
    {
        return '/api/v1/checkIns/'.A::id('zedC').'/signatureRequests';
    }

    /**
     * The card's address the requests for Zed's check-in are made at.
     */
    private function requestsAt(): string
    {
        return self::person('zed').'/check-ins/'.A::id('zedC').'/signature-requests';
    }

    /**
     * The roster.
     */
    private static function card(): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD);
    }

    /**
     * The address of one person's sheet on the roster.
     *
     * @param  string  $registrationWord  The registration's word.
     */
    private static function person(string $registrationWord): string
    {
        return self::card().'/registrations/'.A::id($registrationWord);
    }
}
