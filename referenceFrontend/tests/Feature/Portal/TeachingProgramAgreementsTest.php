<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The teaching card of a class that asks the agreement of its place and one of its program (docs/design.md
 * AGR-5, AGR-6, CNT-7, POR-12), with the client faked: the class's documents as one line under its head;
 * the waiting group, Waiting for a signature; each waiting row saying what is left from the server's `toSign`
 * alone, each document by its title, for an adult and for a minor; one Show code to sign for each document left, each asking its
 * own; Email the link the same; and the code panel saying, once one is signed, what is still left. The
 * card decides nothing: it offers what the server names, and the check-in is the server's.
 */
final class TeachingProgramAgreementsTest extends PortalTestCase
{
    /** The class the tests open. */
    private const string CLASS_WORD = 'laserClass';

    /** The secret the server gives with a code made. */
    private const string SECRET = 'Lq7Rt2Lp9Qz4Xv6Nb1Hc8Jd3Fs5Gm0Ya2Ue7Ko4Wi9';

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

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
    }

    public function test_the_card_names_the_classs_documents_under_its_head_and_the_waiting_group_waiting_to_sign(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptRequests([]);

        $html = (string) $this->get(self::card())->assertOk()->getContent();

        $head = InPlace::part($html, 'cardHead');
        $this->assertStringContainsString('<span data-testid="classDocuments">Documents: <a href="http://localhost/portal/documents/'.A::id('handout').'" data-testid="classDocumentsLink">Laser handout</a>, <a href="http://localhost/portal/documents/'.A::id('laserRules').'" data-testid="classDocumentsLink">Laser safety rules</a></span>', $head);
        $this->assertStringContainsString('Waiting for a signature', InPlace::part($html, 'cardRoster'));
        $this->assertStringContainsString('1 waiting for a signature', InPlace::part($html, 'cardFacts'));
    }

    public function test_a_document_that_is_a_link_is_named_under_the_cards_head_as_a_link_that_opens_in_a_new_tab(): void
    {
        $this->signInTeaching();
        $this->scriptClass([], ['documents' => [['id' => A::id('handout'), 'etag' => '"ra426f763c68a523455ca4e457d33e03c"', 'title' => 'Laser handout', 'description' => '', 'version' => 1, 'bodyFormat' => 'link', 'mustBeSigned' => false, 'linkUrl' => null],
            ['id' => A::id('laserVideo'), 'etag' => '"r7a2b3c4d5e6f708192a3b4c5d6e7f809"', 'title' => 'Laser basics video', 'description' => '', 'version' => 1, 'bodyFormat' => 'link', 'mustBeSigned' => false, 'linkUrl' => 'https://video.example.org/laser']]]);
        $this->scriptRequests([]);

        $head = InPlace::part((string) $this->get(self::card())->assertOk()->getContent(), 'cardHead');

        $this->assertStringContainsString('<span data-testid="classDocuments">Documents: <a href="http://localhost/portal/documents/'.A::id('handout').'" data-testid="classDocumentsLink">Laser handout</a>, '
            .'<a href="https://video.example.org/laser" target="_blank" rel="noopener noreferrer" data-testid="classDocumentsLink">Laser basics video</a> <span class="text-secondary small" data-testid="externalLinkHost">video.example.org, opens in a new tab</span></span>', $head);
    }

    public function test_where_one_is_left_the_group_is_waiting_to_sign_and_the_row_names_it_by_its_title(): void
    {
        $this->signInTeaching();
        $this->scriptClass(['toSign' => [self::agreement(['person'], ['person'])]]);
        $this->scriptRequests([]);

        $roster = InPlace::part((string) $this->get(self::card())->assertOk()->getContent(), 'cardRoster');

        $this->assertStringContainsString('Waiting for a signature (1)', $roster);
        $this->assertStringContainsString('Waiting for a signature: Liability agreement</span>', $roster);
        $this->assertSame(1, substr_count($roster, 'data-testid="rosterRowSigningCode"'), 'One button.');
        $this->assertStringContainsString('href="'.e($this->codePage('liability')).'" data-mh-modal', $roster);
    }

    public function test_a_person_who_arrived_and_has_nothing_left_is_under_not_here_yet_with_check_in_which_checks_them_in(): void
    {
        $this->signInTeaching();
        $this->scriptClass(['toSign' => []]);
        $this->scriptRequests([]);

        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $roster = InPlace::part($html, 'cardRoster');

        $this->assertStringNotContainsString('waitingGroup', $roster);
        $this->assertStringContainsString('Not here yet (1)', $roster);
        $this->assertStringNotContainsString('Show code', $roster);
        $checkIn = self::card().'/registrations/'.A::id('zed').'/check-in';
        $this->assertStringContainsString('<form method="post" action="'.$checkIn.'" class="mh-roster__form" data-testid="rosterRowCheckIn"', $roster);
        $this->assertSame(1, preg_match('#data-testid="rosterRowCheckIn"[^>]*>.*?name="idempotencyKey" value="([0-9a-f]{32})"#s', $roster, $key));
        $this->api->respond('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns', 201, [
            'id' => A::id('zedC'), 'etag' => '"r0d3543d18102a771292b3afe65c2d4a2"', 'registrationId' => A::id('zed'), 'person' => ['id' => A::id('zedP'), 'etag' => '"rddb51a62111df2f32c7992db10111f2e"', 'name' => 'Zed Waiting'],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $this->now->format(C::MOMENT), 'checkedInAt' => $this->now->format(C::MOMENT), 'toSign' => [], 'late' => false, 'leftEarly' => false, 'credentialType' => null,
        ]);

        $this->post($checkIn, ['idempotencyKey' => $key[1] ?? ''])->assertStatus(303)->assertRedirect(self::card());

        $this->assertSame(['registrationId' => A::id('zed')], $this->api->callsTo('POST', '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkIns')[0]['body']);
    }

    public function test_each_waiting_row_says_what_is_left_from_to_sign_for_an_adult_and_for_a_minor(): void
    {
        $this->signInTeaching();
        $this->scriptRequests([]);
        $minor = ['person', 'guardian'];
        $cases = [
            [['toSign' => [self::rules(['person'], ['person'])]], 'Waiting for a signature: Laser safety rules</span>'],
            [[], 'Waiting for a signature: Liability agreement and Laser safety rules</span>'],
            [['toSign' => [self::rules(['guardian'], $minor)]], 'Waiting for a signature: Laser safety rules (a parent or guardian still signs)</span>'],
            [['toSign' => [self::agreement($minor, $minor), self::rules(['person'], $minor)]],
                'Waiting for a signature: Liability agreement (Zed Waiting and a parent or guardian still sign) and Laser safety rules (Zed Waiting still signs)</span>'],
            [['toSign' => [self::agreement(['guardian'], $minor)]], 'Waiting for a signature: Liability agreement (a parent or guardian still signs)</span>'],
        ];
        foreach ($cases as [$fields, $line]) {
            $this->scriptClass($fields);
            $this->assertStringContainsString($line, $this->waitingRow());
        }
    }

    public function test_where_two_are_left_the_row_offers_a_code_for_each_and_each_opens_its_own_documents_page(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptRequests([]);

        $row = $this->waitingRow();

        $this->assertSame(2, substr_count($row, 'data-testid="rosterRowSigningCode"'));
        foreach (['liability' => 'Liability agreement', 'laserRules' => 'Laser safety rules'] as $word => $title) {
            $this->assertMatchesRegularExpression('#<a class="btn btn-primary" href="'.preg_quote(e($this->codePage($word)), '#').'" data-mh-modal[^>]*data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowSigningCode">Code: '.$title.'<span class="visually-hidden"> for Zed Waiting</span></a>#', $row);
        }
        $this->assertStringNotContainsString('<form', $row);
        $this->api->respond('POST', $this->createPath(), 201, $this->request('rules', 'open', ['secret' => self::SECRET]));

        $this->get($this->codePage('laserRules'))->assertOk()->assertSee('secret='.self::SECRET, false);

        $this->assertSame(['delivery' => 'code', 'documentId' => A::id('laserRules')], $this->api->callsTo('POST', $this->createPath())[0]['body']);
    }

    public function test_the_open_code_names_the_agreement_it_asks_and_its_new_code_asks_the_same_again(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('rules', self::SECRET);
        $this->scriptRequests([$this->request('rules', 'open')]);

        $codes = (string) $this->get($this->codePage('laserRules'))->assertOk()->getContent();

        $this->assertSeeInOrderIn($codes, ['<li>They read Laser safety rules and sign it there.</li>', '<li>Once everything is signed, they&#039;re checked in.</li>']);
        $this->assertMatchesRegularExpression('#id="signingNewCode"[^>]*>\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="delivery" value="code">\s*<input type="hidden" name="idempotencyKey" value="[0-9a-f]{32}">\s*<input type="hidden" name="documentId" value="'.A::id('laserRules').'">#', $codes);
    }

    public function test_after_one_of_two_is_signed_the_panel_says_what_is_left(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->makeCode('rules', self::SECRET);
        $this->scriptClass(['toSign' => [self::agreement(['person'], ['person'])]]);
        $this->scriptRequests([$this->request('rules', 'signed')]);

        $html = (string) $this->get($this->codePage())->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<span class="mh-code__word visually-hidden">Used:</span>\s*Zed Waiting signed Laser safety rules\. Still to sign: Liability agreement\.</p>#', $html);
        $this->assertMatchesRegularExpression('#id="signingNewCode"[^>]*>.*?<input type="hidden" name="documentId" value="'.A::id('liability').'">#s', $html, 'New code asks what is left.');
        $this->assertStringContainsString('Waiting for a signature: Liability agreement', InPlace::part((string) $this->get(self::card())->assertOk()->getContent(), 'cardRoster'), 'The row is the server\'s: still waiting.');
    }

    public function test_the_sheet_offers_a_form_and_a_key_for_each_left_and_each_send_names_its_document(): void
    {
        $this->signInTeaching();
        $this->scriptClass(['emailHint' => 'z•••@e•••.org', 'guardianOnRecord' => true]);
        $this->scriptRequests([]);

        $sheet = (string) $this->get(self::person('zed'))->assertOk()->getContent();

        $this->assertStringContainsString('Send to z•••@e•••.org', $sheet);
        $this->assertStringContainsString('Their parent or guardian on record gets it too.', $sheet);

        $this->assertSame(1, substr_count($sheet, 'Email the link'), 'One heading over both.');
        $this->assertSame(2, preg_match_all('#<form method="post" action="'.preg_quote($this->requestsAt(), '#').'" class="mb-[23]" data-testid="rosterSheetEmailLink">(.*?)</form>#s', $sheet, $forms));
        $keys = [];
        foreach ([[A::id('liability'), 'Send Liability agreement'], [A::id('laserRules'), 'Send Laser safety rules']] as $at => [$documentId, $send]) {
            $this->assertSame(1, preg_match('#name="idempotencyKey" value="([0-9a-f]{32})"#', $forms[1][$at], $key));
            $keys[] = $key[1] ?? '';
            $this->assertSame(1, substr_count($forms[1][$at], 'name="documentId"'), 'Each form sends its own document and no other.');
            $this->assertStringContainsString('<input type="hidden" name="documentId" value="'.$documentId.'">', $forms[1][$at]);
            $this->assertStringContainsString('name="email"', $forms[1][$at]);
            $this->assertStringContainsString('data-testid="rosterSheetEmailSend">'.$send.'</button>', $forms[1][$at]);
        }
        $this->assertCount(2, array_unique($keys), 'Each Send carries a key of its own.');
        $this->assertStringContainsString('Waiting for a signature: Liability agreement and Laser safety rules.', $sheet);
        $this->api->respond('POST', $this->createPath(), 201, $this->request('mail', 'open', ['delivery' => 'email', 'addressHint' => 'z•••@e•••.org']));

        $this->post($this->requestsAt(), ['delivery' => 'email', 'email' => '', 'documentId' => A::id('laserRules'), 'idempotencyKey' => $keys[1], 'fromSheet' => '1'])->assertRedirect(self::card());

        $this->assertSame(['delivery' => 'email', 'documentId' => A::id('laserRules')], $this->api->callsTo('POST', $this->createPath())[0]['body']);
    }

    public function test_where_the_programs_one_agreement_alone_is_left_it_is_named_by_its_title_everywhere(): void
    {
        $this->signInTeaching();
        $this->scriptClass(['toSign' => [self::rules(['person'], ['person'])]]);
        $this->scriptRequests([]);

        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $roster = InPlace::part($html, 'cardRoster');
        $sheet = (string) $this->get(self::person('zed'))->assertOk()->getContent();

        $this->assertStringContainsString('Waiting for a signature: Laser safety rules</span>', $roster);
        $this->assertStringContainsString('1 waiting for a signature', InPlace::part($html, 'cardFacts'));
        $this->assertStringContainsString('href="'.e($this->codePage('laserRules')).'" data-mh-modal', $this->waitingRow());
        $this->assertStringContainsString('Waiting for a signature: Laser safety rules.', $sheet);
        $this->assertStringContainsString('<input type="hidden" name="documentId" value="'.A::id('laserRules').'">', $sheet);
        $this->assertStringNotContainsString('Liability agreement', $sheet);
        $this->makeCode('rules', self::SECRET);
        $this->scriptRequests([$this->request('rules', 'open')]);

        $codes = (string) $this->get($this->codePage('laserRules'))->assertOk()->getContent();

        $this->assertStringContainsString('<li>They read Laser safety rules and sign it there.</li>', $codes);
    }

    public function test_a_person_not_here_yet_with_something_to_sign_is_not_waiting_and_says_not_signed_yet(): void
    {
        $this->signInTeaching();
        $amy = ['id' => A::id('amy'), 'etag' => '"r2df4c5e9cb9d120d23c7550895dd764d"', 'person' => ['id' => A::id('amyP'), 'etag' => '"r9339867862e30fc52275e35c94e186ff"', 'name' => 'Amy Later'], 'state' => 'confirmed',
            'toSign' => [self::rules(['person'], ['person'])], 'guestCount' => 0, 'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false];
        $this->scriptClass(['toSign' => [self::agreement(['person'], ['person'])]], [], [$amy]);
        $this->scriptRequests([]);

        $html = (string) $this->get(self::card())->assertOk()->getContent();
        $roster = InPlace::part($html, 'cardRoster');

        $this->assertSeeInOrderIn($roster, ['Waiting for a signature (1)', 'Zed Waiting', 'Not here yet (1)', 'Amy Later', 'Not signed yet']);
        $this->assertStringContainsString('1 waiting for a signature', InPlace::part($html, 'cardFacts'));
    }

    public function test_a_document_the_server_refuses_is_drawn_on_its_code_page_in_the_servers_words(): void
    {
        $this->signInTeaching();
        $this->scriptClass();
        $this->scriptRequests([]);
        $words = 'That document is not one Zed Waiting has left to sign.';
        $this->api->respond('POST', $this->createPath(), 422, A::refusal('unknownReference', $words, ['documentId' => $words]));

        $this->post($this->requestsAt(), ['delivery' => 'code', 'documentId' => A::id('laserRules'), 'idempotencyKey' => bin2hex(random_bytes(16))])->assertStatus(303)->assertRedirect($this->codePage('laserRules'));

        $page = (string) $this->get($this->codePage('laserRules'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-mh-modal-refusal.*'.preg_quote($words, '#').'#s', $page);
        $this->assertCount(1, $this->api->callsTo('POST', $this->createPath()), 'Drawn with the refusal, the page asks no other code.');
    }

    public function test_a_minor_with_the_guardians_part_alone_left_gets_a_code_for_each_and_no_guardian_is_named(): void
    {
        $this->signInTeaching();
        $minor = ['person', 'guardian'];
        $this->scriptClass(['toSign' => [self::agreement(['guardian'], $minor), self::rules(['guardian'], $minor)]]);
        $this->scriptRequests([]);

        $row = $this->waitingRow();

        $this->assertStringContainsString('Waiting for a signature: Liability agreement (a parent or guardian still signs) and Laser safety rules (a parent or guardian still signs)</span>', $row);
        $this->assertStringNotContainsString('Zed Waiting and', $row, 'Only the guardian\'s part is left.');
        $this->assertSame(2, substr_count($row, 'data-testid="rosterRowSigningCode"'));
        $this->api->respond('POST', $this->createPath(), 201, $this->request('rules', 'open', ['secret' => self::SECRET, 'stillToSign' => ['guardian'], 'signers' => $minor]));

        $this->post($this->requestsAt(), ['delivery' => 'code', 'documentId' => A::id('laserRules'), 'idempotencyKey' => bin2hex(random_bytes(16))])->assertStatus(303);

        $this->assertSame(['delivery' => 'code', 'documentId' => A::id('laserRules')], $this->api->callsTo('POST', $this->createPath())[0]['body']);
    }

    public function test_without_the_permission_each_code_and_each_send_is_drawn_disabled_in_place_of_being_left_out(): void
    {
        $this->signInTeaching();
        $this->scriptClass([], ['yours' => [...$this->classResponse()['yours'], 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]]);
        $this->scriptRequests([]);

        $row = $this->waitingRow();
        $sheet = (string) $this->get(self::person('zed'))->assertOk()->getContent();

        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" disabled title="You do not have permission for this." data-testid="rosterRowSigningCode">Code: Liability agreement<span class="visually-hidden">, You do not have permission for this.</span></button>', $row);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" disabled title="You do not have permission for this." data-testid="rosterRowSigningCode">Code: Laser safety rules<span class="visually-hidden">, You do not have permission for this.</span></button>', $row);
        $this->assertStringNotContainsString('<form', $row);
        $this->assertSame(2, substr_count($sheet, 'disabled title="You do not have permission for this." data-testid="rosterSheetEmailSend"'));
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
        return C::session(self::CLASS_WORD, 'Laser basics', $this->now->setTime(18, 0), [
            'priceFor' => 'member', 'agreementsAsked' => true,
            'documents' => [['id' => A::id('handout'), 'etag' => '"ra426f763c68a523455ca4e457d33e03c"', 'title' => 'Laser handout', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => false, 'linkUrl' => null], ['id' => A::id('laserRules'), 'etag' => '"r1cc1cc3c4d100541c74d890c2dd99ac1"', 'title' => 'Laser safety rules', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null]],
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false],
            'instructors' => [['id' => $this->personId, 'etag' => '"r7ee0a2efd63f4d629285c97271f219f5"', 'name' => 'Sample Member', 'photoUrl' => null]],
            ...$fields,
        ]);
    }

    /**
     * Script the class and its roster: Zed, who arrived and waits to sign the agreement of the class's
     * place and the program's, unless the fields say otherwise.
     *
     * @param  array<string, mixed>  $registrant  Zed's registration's fields in place of the defaults.
     * @param  array<string, mixed>  $fields  The class's fields in place of the defaults.
     * @param  list<array<string, mixed>>  $others  Other registrations on the roster, after Zed's, with no check-in.
     */
    private function scriptClass(array $registrant = [], array $fields = [], array $others = []): void
    {
        $id = A::id(self::CLASS_WORD);
        $this->api->fallback('GET', '/api/v1/sessions/'.$id, 200, $this->classResponse($fields));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/registrations', 200, A::list([[
            'id' => A::id('zed'),
            'etag' => '"r5990c168679d5dcfe1044a27c7212f20"', 'person' => ['id' => A::id('zedP'), 'etag' => '"rddb51a62111df2f32c7992db10111f2e"', 'name' => 'Zed Waiting'], 'state' => 'confirmed', 'toSign' => [self::agreement(['person'], ['person']), self::rules(['person'], ['person'])], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false, ...$registrant,
        ], ...$others]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/checkIns', 200, A::list([[
            'id' => A::id('zedC'),
            'etag' => '"r0d3543d18102a771292b3afe65c2d4a2"', 'registrationId' => A::id('zed'), 'person' => ['id' => A::id('zedP'), 'etag' => '"rddb51a62111df2f32c7992db10111f2e"', 'name' => 'Zed Waiting'],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $this->now->format(C::MOMENT), 'checkedInAt' => null, 'toSign' => [self::agreement(['person'], ['person']), self::rules(['person'], ['person'])], 'late' => false, 'leftEarly' => false, 'credentialType' => null,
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
        $this->post($this->requestsAt(), ['delivery' => 'code', 'documentId' => A::id('laserRules'), 'idempotencyKey' => bin2hex(random_bytes(16))])->assertStatus(303)->assertRedirect($this->codePage('laserRules'));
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
            'agreement' => ['documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules', 'body' => "You take part at your own risk.\n", 'bodyFormat' => 'plain', 'pdf' => null, 'files' => []], 'place' => null, 'forName' => 'Zed Waiting', 'stillToSign' => ['person'], 'signers' => ['person'],
            'session' => ['id' => A::id(self::CLASS_WORD), 'etag' => '"rf663c5f0090a15c1fe0052d024119071"', 'title' => 'Laser basics', 'startsAt' => $this->now->setTime(18, 0)->format(C::MOMENT), 'toSign' => []],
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

    /**
     * The agreement the class's place lists, as a check-in names it left to sign.
     *
     * @param  list<string>  $stillToSign  Who still signs it.
     * @param  list<string>  $signers  The parts it takes.
     * @return array<string, mixed>
     */
    private static function agreement(array $stillToSign, array $signers): array
    {
        return ['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => $stillToSign, 'signers' => $signers];
    }

    /**
     * The program's agreement, as a check-in names it left to sign.
     *
     * @param  list<string>  $stillToSign  Who still signs it.
     * @param  list<string>  $signers  The parts it takes.
     * @return array<string, mixed>
     */
    private static function rules(array $stillToSign, array $signers): array
    {
        return ['documentId' => A::id('laserRules'), 'title' => 'Laser safety rules', 'stillToSign' => $stillToSign, 'signers' => $signers];
    }
}
