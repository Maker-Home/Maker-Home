<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson;
use App\Http\Middleware\RespondToModal;
use App\Support\Kit\NoPermission;
use App\Support\Portal\OnboardingWords;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;
use Tests\Support\RequirementAnswers as R;

/**
 * The step of a credential a person's onboarding requires (docs/design.md MEM-22, CERT-15, ACC-6, ACC-18, ACC-28),
 * with the client faked: titled by what it accepts, an access card, a QR badge or either, with Assign card, Scan
 * badge or both, whatever the organization's hardware reads; done or not as the server says, with no card, with
 * one, with one unassigned, and for a caller who may not see cards; Assign card's form, its two fields and its
 * save from the modal, after which the steps read again say the card is assigned; a refusal drawn in the modal
 * in the server's words with the number's field empty and the name kept; Assign card drawn disabled without the
 * permission to assign a card; Scan badge, which says whose the badge is or the server's refusal, drawn disabled
 * without the permission to list people and gone once the badge has been used. The card's number and the
 * badge's code are each held to be in no page, address, session, flashed field or log line after they are sent.
 */
final class OnboardingCredentialTest extends PortalTestCase
{
    /** The person onboarded. */
    private const string NEW_MEMBER = 'newMemberxxxxxxxxxxxxx';

    /** Their page. */
    private const string PAGE = '/portal/onboarding/'.self::NEW_MEMBER;

    /** Their page, as an address the frontend writes. */
    private const string PAGE_ADDRESS = 'http://localhost'.self::PAGE;

    /** Assign card's form. */
    private const string FORM = self::PAGE_ADDRESS.'/accessCards/new';

    /** Their record on the API. */
    private const string PERSON = '/api/v1/people/'.self::NEW_MEMBER;

    /** Where a card is assigned. */
    private const string CARDS = self::PERSON.'/accessCards';

    /** A card's number as a desk's card reader types it, with the zeros that lead it. */
    private const string NUMBER = '0000510001';

    /** A member's badge as the camera reads it. */
    private const string BADGE = 'MHB1.Tq8Lr2TzKc6Nv4Yb9Jd3Hs5Fx7Gm1Pa0Ue.k3Vt9Rz2Qw6Ly8Nc4Bd1Hf5Xs7Jm0Gp';

    /** What a person who onboards and gives cards holds. */
    private const array ONBOARDS = ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.agreementSignature.view', 'members.identityCheck.view', 'members.identityCheck.create',
        'members.privatePhoto.edit', 'access.accessCard.view', 'access.accessCard.create'];

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    /** The log, kept in memory. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_the_step_is_titled_by_what_the_requirement_accepts_and_offers_its_acts_whatever_hardware_reads(): void
    {
        $offers = [];
        foreach (['accessCard' => 'Access card', 'badge' => 'QR badge', 'either' => 'Access card or QR badge'] as $accepts => $title) {
            $this->scriptPage([], accepts: $accepts, reads: false);
            $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
            $this->assertStringContainsString('<span class="mh-onboarding__name">'.$title.'</span>', $steps, $accepts);
            $offers[$accepts] = [str_contains($steps, 'data-testid="stepCredentialCard">Assign card</a>'), str_contains($steps, 'action="'.self::PAGE_ADDRESS.'/badgeScans"')];
        }

        $this->assertSame(['accessCard' => [true, false], 'badge' => [false, true], 'either' => [true, true]], $offers, 'Assign card where a card is accepted, Scan badge where a badge is.');
    }

    public function test_with_no_card_the_step_says_so_and_assign_card_opens_the_form_in_the_modal(): void
    {
        $this->scriptPage([]);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertSame(['include' => 'agreements,identityChecks,accessCards,certificationHoldings,signatureRequests'], $this->api->callsTo('GET', self::PERSON)[0]['query']);
        $this->assertStringContainsString('data-testid="onboardingCount">0 of 3 done</p>', $steps);
        $this->assertStringContainsString('data-testid="stepCredentialLine">No card yet.</span>', $steps);
        $this->assertStringContainsString('href="'.self::FORM.'" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::STEPS.'" data-testid="stepCredentialCard">Assign card</a>', $steps);
        $this->assertMatchesRegularExpression('#id="stepCredential".*id="stepPhoto".*id="stepGrant"#s', $steps, 'What is required comes first, then the fields, then Grant.');
    }

    public function test_with_a_card_the_step_is_done_and_says_when_and_by_whom_the_newest_was_assigned(): void
    {
        $this->scriptPage([
            self::card('green', 'Green fob', $this->today('10:05'), ['assignedBy' => ['id' => A::id('admin'), 'etag' => '"r7450253b96711b1af3e5f726217bd8af"', 'name' => 'Sample Admin']]),
            self::card('blue', 'Blue fob', $this->now->modify('-3 days')->format('Y-m-d\TH:i:s\Z')),
        ]);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="onboardingCount">1 of 3 done</p>', $steps);
        $this->assertStringContainsString('data-testid="stepCredentialLine">Card assigned at 10:05 by Sample Admin</span>', $steps);
        $this->assertStringContainsString('data-testid="stepCredentialCard">Assign another</a>', $steps);
        $this->assertMatchesRegularExpression('#id="stepCredential".*?mh-onboarding__mark--done#s', $steps);
    }

    public function test_a_card_unassigned_is_no_card(): void
    {
        $this->scriptPage([self::card('lost', 'Lost fob', $this->today('09:00'), ['unassignedAt' => $this->today('11:00')])]);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="onboardingCount">0 of 3 done</p>', $steps);
        $this->assertStringContainsString('data-testid="stepCredentialLine">No card yet.</span>', $steps);
        $this->assertStringContainsString('data-testid="stepCredentialCard">Assign card</a>', $steps);
    }

    public function test_the_form_takes_the_number_in_a_field_the_browser_keeps_nothing_of_and_an_optional_name(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);

        $form = $this->get(self::FORM);

        self::assertPortalPage($form);
        $form->assertSee('action="'.self::PAGE_ADDRESS.'/accessCards"', false);
        $form->assertSeeInOrder(['Assign card', 'Card number', 'Hold the card to the desk reader, or type its number.', 'Name', 'placeholder="Card"', 'What the card is listed by.', '>Assign</button>'], false);
        $document = HTMLDocument::createFromString((string) $form->getContent(), LIBXML_NOERROR);
        $number = $document->querySelector('[data-testid="cardNumber"]');
        $this->assertNotNull($number);
        $this->assertSame('cardNumber', $number->getAttribute('name'));
        $this->assertSame('text', $number->getAttribute('type'));
        $this->assertSame('off', $number->getAttribute('autocomplete'));
        $this->assertTrue($number->hasAttribute('autofocus'), 'The desk reader types into it at once.');
        $this->assertSame('', $number->getAttribute('value'), 'The number\'s field is drawn with no value.');
        $name = $document->querySelector('[data-testid="cardName"]');
        $this->assertNotNull($name);
        $this->assertFalse($name->hasAttribute('required'));
        $this->assertNull($document->querySelector('input[name="idempotencyKey"]'), 'The operation takes no key.');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON), 'The form reads nothing of the person.');
    }

    public function test_assign_sends_the_number_as_typed_and_the_steps_redraw_in_place_with_the_card(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('POST', self::CARDS, 201, self::card('green', 'Green fob', $this->today('11:50')));
        $this->api->answer('POST', self::CARDS, 201, self::card('green', 'Card', $this->today('11:51')));

        $saved = $this->call('POST', self::PAGE.'/accessCards', ['cardNumber' => self::NUMBER, 'name' => 'Green fob'], [], [], InPlace::fromModal(self::PAGE));
        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE_ADDRESS);
        $this->post(self::PAGE.'/accessCards', ['cardNumber' => 'ab12CD', 'name' => ''])->assertRedirect(self::PAGE_ADDRESS);

        $sent = $this->api->callsTo('POST', self::CARDS);
        $this->assertTrue($sent[0]['body'] === ['number' => self::NUMBER, 'name' => 'Green fob'], 'The number is sent with its zeros, as typed.');
        $this->assertTrue($sent[1]['body'] === ['number' => 'ab12CD'], 'Its letters keep their case, and a name left empty is not sent.');
        $this->assertArrayNotHasKey('Idempotency-Key', $sent[0]['headers']);
        $this->scriptPage([self::card('green', 'Green fob', $this->today('11:50'), ['assignedBy' => ['id' => $this->personId, 'etag' => '"r581ab69309ab161e684abe047d45f8de"', 'name' => 'Sample Member']])]);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::STEPS))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="stepCredentialLine">Card assigned at 11:50 by Sample Member</span>', InPlace::part($html, ShowOnboardingPerson::STEPS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.OnboardingWords::CARD_ASSIGNED.'</div>', $html);
        $this->assertFalse(str_contains((string) $saved->headers->get(RespondToModal::GO_HEADER), self::NUMBER), 'No address carries the number.');
        $this->assertNumberKeptNowhere(self::NUMBER, $html);
        $this->assertNumberKeptNowhere('ab12CD');
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string, 3: array<string, string>}>
     */
    public static function refusals(): array
    {
        return [
            'a card assigned already' => [409, 'accessCardTaken', 'This card is assigned already. Unassign it first, or use another card.', ['number' => 'This card is assigned already.']],
            'a child who never signed in' => [422, 'signInNotSetUp', 'This person has not set up their own way to sign in yet, so they are given no card.', []],
        ];
    }

    /**
     * @param  array<string, string>  $fields  The fields the refusal names.
     */
    #[DataProvider('refusals')]
    public function test_a_refusal_is_drawn_in_the_modal_in_the_servers_words_with_the_number_empty_and_the_name_kept(int $status, string $code, string $message, array $fields): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('POST', self::CARDS, $status, A::refusal($code, $message, $fields));

        $refused = $this->call('POST', self::PAGE.'/accessCards', ['cardNumber' => self::NUMBER, 'name' => 'Blue fob'], [], [], InPlace::fromModal(self::PAGE));
        $refused->assertRedirect(self::FORM);
        $this->assertFalse(str_contains((string) $refused->headers->get('Location'), self::NUMBER), 'No address carries the number.');
        $this->assertSame('Blue fob', session('_old_input.name'), 'The name is flashed for the form drawn again.');
        $this->assertNumberKeptNowhere(self::NUMBER);
        $this->signInAsMember(permissions: self::ONBOARDS);
        $drawn = $this->get(self::FORM, ['MH-Modal' => '1'])->assertOk();

        $drawn->assertSee('data-mh-modal-refusal', false)->assertSee($message);
        $html = (string) $drawn->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $number = $document->querySelector('[data-testid="cardNumber"]');
        $this->assertNotNull($number);
        $this->assertSame('', $number->getAttribute('value'), 'The number\'s field is drawn empty.');
        if (isset($fields['number'])) {
            $this->assertStringContainsString('is-invalid', (string) $number->getAttribute('class'));
            $this->assertSame($fields['number'], trim((string) $document->querySelector('#onboardingAccessCard-number-error')?->textContent), 'The words for the number are drawn beside its field.');
        }
        $this->assertSame('Blue fob', $document->querySelector('[data-testid="cardName"]')?->getAttribute('value'), 'The name comes back.');
        $this->assertNumberKeptNowhere(self::NUMBER, $html);
    }

    public function test_assign_card_is_drawn_disabled_without_the_permission_to_assign_one(): void
    {
        $this->scriptPage([], permissions: array_values(array_diff(self::ONBOARDS, ['access.accessCard.create'])));

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'stepCredentialCard');
        InPlace::assertDisabledIn(InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS), 'stepCredentialCard', NoPermission::WORDS);
        $page->assertDontSee('href="'.self::FORM.'"', false);
    }

    public function test_a_caller_who_may_assign_cards_and_not_see_them_is_offered_assign_card(): void
    {
        $this->scriptPage(null, permissions: array_values(array_diff(self::ONBOARDS, ['access.accessCard.view'])));

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('href="'.self::FORM.'" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::STEPS.'" data-testid="stepCredentialCard">'.OnboardingWords::ASSIGN_CARD.'</a>', $steps);
        $this->assertStringContainsString('data-testid="stepCredentialLine">'.OnboardingWords::NO_CARD.'</span>', $steps);
    }

    public function test_two_credential_steps_have_ids_of_their_own_and_one_scan_panel(): void
    {
        $this->scriptPage([], requirements: [R::credential('badge', false), R::credential('either', false)]);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertSame(1, substr_count($steps, ' id="stepCredentialBadge"'));
        $this->assertSame(1, substr_count($steps, ' id="stepCredentialEither"'));
        $this->assertSame([1, 1], [substr_count($steps, ' id="scanPanel"'), substr_count($steps, ' id="scanForm"')], 'One scan meets both, so one scanner is drawn.');
        $this->assertMatchesRegularExpression('#id="stepCredentialBadge".*id="scanForm".*id="stepCredentialEither"#s', $steps, 'On the first step that accepts the badge.');
    }

    public function test_the_scan_panel_goes_to_the_first_badge_step_shown_and_enabled(): void
    {
        $this->scriptPage([], permissions: ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.courseField.edit'], requirements: [R::credential('either', null), R::credential('badge', false)]);

        $page = $this->get(self::PAGE)->assertOk();
        $steps = InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertSame([1, 1], [substr_count($steps, ' id="scanPanel"'), substr_count($steps, ' id="scanForm"')]);
        $this->assertMatchesRegularExpression('#id="stepCredentialEither".*id="stepCredentialBadge".*id="scanForm"#s', $steps, 'The scanner is on the badge step the caller may act on.');
        self::assertControlDisabled($page, 'stepCredentialCard');
    }

    public function test_a_caller_who_may_neither_see_nor_assign_cards_is_drawn_the_step_done_or_not_as_the_server_says(): void
    {
        $permissions = array_values(array_diff(self::ONBOARDS, ['access.accessCard.view', 'access.accessCard.create']));
        $this->scriptPage(null, permissions: $permissions, met: true);
        $done = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
        $this->scriptPage(null, permissions: $permissions, met: false);
        $page = $this->get(self::PAGE)->assertOk();
        $toDo = InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="stepCredentialLine">'.OnboardingWords::CARD_ASSIGNED.'</span>', $done);
        $this->assertMatchesRegularExpression('#id="stepCredential".*?mh-onboarding__mark--done#s', $done);
        $this->assertStringContainsString('data-testid="stepCredentialLine">'.OnboardingWords::NO_CARD.'</span>', $toDo);
        self::assertControlDisabled($page, 'stepCredentialCard');
    }

    public function test_scan_badge_reads_the_badge_once_and_says_whose_it_is_keeping_no_code(): void
    {
        $this->scriptPage([], accepts: 'badge');
        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
        $this->assertStringContainsString('data-testid="stepCredentialLine">'.OnboardingWords::NO_BADGE.'</span>', $steps);
        $this->assertMatchesRegularExpression('#<form method="post" action="'.self::PAGE_ADDRESS.'/badgeScans" id="scanForm" hidden="" data-mh-target="'.ShowOnboardingPerson::STEPS.'">.*?name="credential" value="">#s', $steps);
        $this->assertStringContainsString('Scan badge</button>', $steps);

        $answers = ['theirs' => '', 'another' => '', 'refused' => ''];
        foreach (['theirs' => [200, self::row(self::NEW_MEMBER, 'Sam')], 'another' => [200, self::row(A::id('other'), 'Someone Else')],
            'refused' => [422, ['error' => A::refusal('credentialNotAccepted', 'This code is not known.')['error'] + ['reason' => 'credentialUnknown']]]] as $case => [$status, $body]) {
            $this->api->answer('POST', '/api/v1/people/identify', $status, $body);
            $this->call('POST', self::PAGE.'/badgeScans', ['credential' => self::BADGE], [], [], InPlace::pressed(ShowOnboardingPerson::STEPS, self::PAGE_ADDRESS))
                ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE_ADDRESS);
            $this->scriptPage([], accepts: 'badge');
            $answers[$case] = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::STEPS))->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
        }

        $this->assertSame(['code' => self::BADGE], $this->api->callsTo('POST', '/api/v1/people/identify')[0]['body']);
        $this->assertMatchesRegularExpression('#mh-scan__answer--accepted.*?The badge is Sam(?:&\#039;|\')s\.#s', $answers['theirs']);
        $this->assertMatchesRegularExpression('#mh-scan__answer--refused.*?That badge is someone else(?:&\#039;|\')s\.#s', $answers['another']);
        $this->assertMatchesRegularExpression('#mh-scan__answer--refused.*?This code is not known\.#s', $answers['refused']);
        foreach ($answers as $case => $drawn) {
            $this->assertStringNotContainsString(self::BADGE, $drawn, $case.': the page drawn after the scan holds no code.');
        }
        $this->assertFalse(str_contains(serialize($this->app['session.store']->all()), self::BADGE), 'The code is kept nowhere in the session.');
        $this->assertFalse(str_contains((string) json_encode($this->log->entries()), self::BADGE), 'No log line holds the code.');
    }

    public function test_scan_badge_is_drawn_disabled_without_the_permission_to_list_people_and_is_gone_once_met(): void
    {
        $this->scriptPage([], accepts: 'badge', permissions: array_values(array_diff(self::ONBOARDS, ['members.person.identify', 'members.personList.view'])));
        $page = $this->get(self::PAGE)->assertOk();
        self::assertControlDisabled($page, 'scanPanelButton');
        $page->assertDontSee('id="scanForm"', false);

        $this->scriptPage([], accepts: 'badge', met: true);
        $done = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
        $this->assertStringContainsString('data-testid="stepCredentialLine">'.OnboardingWords::BADGE_USED.'</span>', $done);
        $this->assertStringNotContainsString('scanForm', $done, 'A badge used already meets it without a scan.');
    }

    /**
     * Script the page's reads from the start, for a person who onboards signed in: the organization, whose
     * hardware reads cards or not, the person with their cards, the orientation required to enter, and what it
     * requires, a credential that accepts what is given, met where the person holds a card now unless said.
     *
     * @param  ?list<array<string, mixed>>  $cards  Their cards, newest first; null where the read gives none.
     * @param  string  $accepts  What the credential accepts.
     * @param  bool  $reads  Whether any hardware reads access cards.
     * @param  list<string>  $permissions  What the person who onboards holds.
     * @param  ?bool  $met  Whether the server says the person meets it; null for whether a card is held now.
     * @param  ?list<array<string, mixed>>  $requirements  What is required in place of the one credential; null for it.
     */
    private function scriptPage(?array $cards, string $accepts = 'accessCard', bool $reads = true, array $permissions = self::ONBOARDS, ?bool $met = null, ?array $requirements = null): void
    {
        $this->api->forgetAnswers();
        // Answered first, before the one the sign-in scripts, so that the page's one read of it is this.
        $this->api->answer('GET', '/api/v1/organization', 200, ['readsAccessCards' => $reads, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization'] + A::organization());
        $this->signInAsMember(permissions: $permissions);
        $included = ['agreements' => A::list([]), 'identityChecks' => A::list([]), 'certificationHoldings' => A::list([])];
        if ($cards !== null) {
            $included['accessCards'] = A::list($cards);
        }
        $this->api->answer('GET', self::PERSON, 200, self::personAnswer(self::NEW_MEMBER, [
            'displayName' => 'Sam', 'legalName' => 'Samuel Sample', 'legalNameLocked' => false, 'privatePhoto' => null, 'standing' => 'good', 'guardians' => [],
            'included' => $included, 'includable' => array_keys($included), 'includeWaiting' => [],
        ]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([R::orientation()]));
        $held = array_filter($cards ?? [], static fn (array $card): bool => $card['unassignedAt'] === null) !== [];
        $this->api->answer('GET', self::PERSON.'/requirements', 200, R::list(self::NEW_MEMBER, $requirements ?? [R::credential($accepts, $met ?? $held)]));
        $this->api->fallback('GET', self::PERSON.'/photo', 404, A::refusal('notFound', 'There is no such photo.'));
    }

    /**
     * A person as the list of people gives them, as a scan answers.
     *
     * @param  string  $id  Their id.
     * @param  string  $displayName  Their name.
     * @return array<string, mixed>
     */
    private static function row(string $id, string $displayName): array
    {
        return ['id' => $id, 'etag' => '"rc8525bdf574a61a34fb2554cc8ca473d"', 'displayName' => $displayName, 'legalName' => $displayName, 'createdAt' => '2030-01-15T15:00:00Z', 'standing' => 'good'];
    }

    /**
     * A moment today, at a time where the organization is.
     *
     * @param  string  $time  The time, as `H:i`.
     */
    private function today(string $time): string
    {
        return $this->now->setTimeFromTimeString($time)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Assert that a card's number is in no page drawn, no session entry, no field flashed and no log line.
     * Each is held as a yes or no, so that a failure's message never prints the number.
     *
     * @param  string  $number  The number.
     * @param  string  $page  A page drawn after it was sent.
     */
    private function assertNumberKeptNowhere(string $number, string $page = ''): void
    {
        $this->assertFalse(str_contains($page, $number), 'No page draws the number.');
        $this->assertFalse(str_contains(serialize($this->app['session.store']->all()), $number), 'The session holds no number, nor any field flashed.');
        $this->assertFalse(str_contains((string) json_encode($this->log->entries()), $number), 'No log line holds the number.');
    }

    /**
     * An access card of the person's as the API answers it, assigned by nobody named and current.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  string  $assignedAt  When it was assigned.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function card(string $word, string $name, string $assignedAt, array $fields = []): array
    {
        return ['id' => A::id($word), 'etag' => '"rdbac3acd2d5c5704b22fcbb81f697103"', 'personId' => self::NEW_MEMBER, 'name' => $name, 'assignedAt' => $assignedAt, 'unassignedAt' => null, 'assignedBy' => null, ...$fields];
    }
}
