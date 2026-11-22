<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use App\Support\Portal\OnboardingWords;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * Step 4 of a person's onboarding, the access card (docs/design.md MEM-22, ACC-6, ACC-18), with the client
 * faked: the step left out, and not counted, where the organization's hardware reads no cards; drawn with
 * no card, with one, and with one unassigned; Assign card's form, its two fields and its save from the
 * modal, after which the steps read again say the card is assigned; a refusal drawn in the modal in the
 * server's words with the number's field empty and the name kept; the button drawn disabled without the
 * permission to assign a card, and the line that says so without the permission to see them. The number
 * is a member's secret, and is held to be in no page, address, session, flashed field or log line after
 * it is sent.
 */
final class OnboardingCardTest extends PortalTestCase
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

    /** What a person who onboards and gives cards holds. */
    private const array ONBOARDS = ['members.person.list', 'members.person.view', 'members.agreement.view', 'members.identityCheck.view', 'members.identityCheck.record',
        'members.privatePhoto.set', 'access.accessCard.view', 'access.accessCard.assign'];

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

    public function test_the_step_is_left_out_and_not_counted_where_no_hardware_reads_cards(): void
    {
        $this->scriptPage([self::card('blue', 'Blue fob', $this->today('10:05'))], reads: false);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringNotContainsString('stepCard', $steps);
        $this->assertStringContainsString('data-testid="onboardingCount">1 of 3 done</p>', $steps);
    }

    public function test_with_no_card_the_step_says_so_and_assign_card_opens_the_form_in_the_modal(): void
    {
        $this->scriptPage([]);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertSame(['include' => 'agreements,identityChecks,accessCards,certificationHoldings,signatureRequests'], $this->api->callsTo('GET', self::PERSON)[0]['query']);
        $this->assertStringContainsString('data-testid="onboardingCount">1 of 4 done</p>', $steps);
        $this->assertStringContainsString('data-testid="stepCardLine">No card yet.</span>', $steps);
        $this->assertStringContainsString('href="'.self::FORM.'" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::STEPS.'" data-testid="stepCardAction">Assign card</a>', $steps);
        $this->assertMatchesRegularExpression('#id="stepPhoto".*id="stepCard".*#s', $steps, 'The card comes after the photo.');
    }

    public function test_with_a_card_the_step_is_done_and_says_when_and_by_whom_the_newest_was_assigned(): void
    {
        $this->scriptPage([
            self::card('green', 'Green fob', $this->today('10:05'), ['assignedBy' => ['id' => A::id('admin'), 'etag' => '"r7450253b96711b1af3e5f726217bd8af"', 'name' => 'Sample Admin']]),
            self::card('blue', 'Blue fob', $this->now->modify('-3 days')->format('Y-m-d\TH:i:s\Z')),
        ]);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="onboardingCount">2 of 4 done</p>', $steps);
        $this->assertStringContainsString('data-testid="stepCardLine">Card assigned at 10:05 by Sample Admin</span>', $steps);
        $this->assertStringContainsString('data-testid="stepCardAction">Assign another</a>', $steps);
        $this->assertMatchesRegularExpression('#id="stepCard".*?mh-onboarding__mark--done#s', $steps);
    }

    public function test_a_card_unassigned_is_no_card(): void
    {
        $this->scriptPage([self::card('lost', 'Lost fob', $this->today('09:00'), ['unassignedAt' => $this->today('11:00')])]);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="onboardingCount">1 of 4 done</p>', $steps);
        $this->assertStringContainsString('data-testid="stepCardLine">No card yet.</span>', $steps);
        $this->assertStringContainsString('data-testid="stepCardAction">Assign card</a>', $steps);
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
        $this->assertFalse($number->hasAttribute('value'), 'The number\'s field is drawn with no value.');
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
        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE_ADDRESS);
        $this->post(self::PAGE.'/accessCards', ['cardNumber' => 'ab12CD', 'name' => ''])->assertRedirect(self::PAGE_ADDRESS);

        $sent = $this->api->callsTo('POST', self::CARDS);
        $this->assertTrue($sent[0]['body'] === ['number' => self::NUMBER, 'name' => 'Green fob'], 'The number is sent with its zeros, as typed.');
        $this->assertTrue($sent[1]['body'] === ['number' => 'ab12CD'], 'Its letters keep their case, and a name left empty is not sent.');
        $this->assertArrayNotHasKey('Idempotency-Key', $sent[0]['headers']);
        $this->scriptPage([self::card('green', 'Green fob', $this->today('11:50'), ['assignedBy' => ['id' => $this->personId, 'etag' => '"r581ab69309ab161e684abe047d45f8de"', 'name' => 'Sample Member']])]);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::STEPS))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="stepCardLine">Card assigned at 11:50 by Sample Member</span>', InPlace::part($html, ShowOnboardingPerson::STEPS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.OnboardingWords::CARD_ASSIGNED.'</div>', $html);
        $this->assertFalse(str_contains((string) $saved->headers->get(AnswerModal::GO_HEADER), self::NUMBER), 'No address carries the number.');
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
        $this->assertFalse($number->hasAttribute('value'), 'The number\'s field is drawn empty.');
        if (isset($fields['number'])) {
            $this->assertStringContainsString('is-invalid', (string) $number->getAttribute('class'));
            $this->assertSame($fields['number'], trim((string) $document->querySelector('#onboardingAccessCard-number-error')?->textContent), 'The words for the number are drawn beside its field.');
        }
        $this->assertSame('Blue fob', $document->querySelector('[data-testid="cardName"]')?->getAttribute('value'), 'The name comes back.');
        $this->assertNumberKeptNowhere(self::NUMBER, $html);
    }

    public function test_assign_card_is_drawn_disabled_without_the_permission_to_assign_one(): void
    {
        $this->scriptPage([], permissions: array_values(array_diff(self::ONBOARDS, ['access.accessCard.assign'])));

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'stepCardAction');
        InPlace::assertDisabledIn(InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS), 'stepCardAction', NoPermission::WORDS);
        $page->assertDontSee('href="'.self::FORM.'"', false);
    }

    public function test_without_the_permission_to_see_cards_the_step_says_so_in_place_of_its_line(): void
    {
        $this->scriptPage(null, permissions: array_values(array_diff(self::ONBOARDS, ['access.accessCard.view'])));

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="stepCardLine">'.OnboardingWords::CARDS_NOT_SHOWN.'</span>', $steps);
        $this->assertStringContainsString('data-testid="stepCardAction">Assign card</a>', $steps);
    }

    public function test_the_step_is_left_out_for_a_caller_who_may_neither_see_nor_assign_cards(): void
    {
        $this->scriptPage(null, permissions: array_values(array_diff(self::ONBOARDS, ['access.accessCard.view', 'access.accessCard.assign'])));

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringNotContainsString('stepCard', $steps);
    }

    /**
     * Script the page's reads from the start, for a person who onboards signed in: the organization, whose
     * hardware reads cards or not, the person with their cards, and nothing required to enter.
     *
     * @param  ?list<array<string, mixed>>  $cards  Their cards, newest first; null where the read gives none.
     * @param  bool  $reads  Whether any hardware reads access cards.
     * @param  list<string>  $permissions  What the person who onboards holds.
     */
    private function scriptPage(?array $cards, bool $reads = true, array $permissions = self::ONBOARDS): void
    {
        $this->api->forgetAnswers();
        // Answered first, before the one the sign-in scripts, so that the page's one read of it is this.
        $this->api->answer('GET', '/api/v1/organization', 200, ['readsAccessCards' => $reads, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true] + A::organization());
        $this->signInAsMember(permissions: $permissions);
        $included = ['agreements' => A::list([]), 'identityChecks' => A::list([]), 'certificationHoldings' => A::list([])];
        if ($cards !== null) {
            $included['accessCards'] = A::list($cards);
        }
        $this->api->answer('GET', self::PERSON, 200, self::personAnswer(self::NEW_MEMBER, [
            'displayName' => 'Sam', 'legalName' => 'Samuel Sample', 'legalNameLocked' => false, 'privatePhoto' => null, 'standing' => 'good', 'guardians' => [],
            'included' => $included, 'includable' => array_keys($included), 'includeWaiting' => [],
        ]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([]));
        $this->api->fallback('GET', self::PERSON.'/photo', 404, A::refusal('notFound', 'There is no such photo.'));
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
