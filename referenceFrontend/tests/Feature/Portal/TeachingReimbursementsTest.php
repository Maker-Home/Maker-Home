<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Kit\Repeater;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * An instructor's reimbursement requests on the class's card, on the member's side (docs/design.md PAY-74,
 * PAY-78, POR-12), with the client faked: the card lists the person's own requests on the class with where each
 * stands and offers Ask for a reimbursement, drawn disabled for a person the class does not name; the form sends
 * the amount, what it was for and the receipt's pictures in base64 with its key, and a refusal comes back with what
 * was typed kept; Withdraw redraws the requests in place.
 */
final class TeachingReimbursementsTest extends PortalTestCase
{
    /** The class every test opens. */
    private const string CLASS_WORD = 'woodClass';

    /** A picture of a receipt, as a phone sends it. */
    private const string RECEIPT = "\x89PNG\r\n\x1A\nreceipt";

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->giveClassesReads();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $id = A::id(self::CLASS_WORD);
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/registrations', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/checkIns', 200, A::list([]));
    }

    /**
     * Sign an instructor in.
     */
    private function signInTeaching(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
    }

    /**
     * The class, tomorrow evening, as the server answers it to the person.
     *
     * @param  bool  $named  Whether the class names the person as one of its instructors.
     * @return array<string, mixed>
     */
    private function taught(bool $named = true): array
    {
        return C::session(self::CLASS_WORD, 'Woodshop basics', $this->now->addDay()->setTime(18, 0), [
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => $named, 'maySubmitAttendance' => $named],
            'instructors' => $named ? [['id' => A::id('signedIn'), 'etag' => '"rdca38957793b630deedc159ce6e52fed"', 'name' => 'Sample Member', 'photoUrl' => null]] : [],
        ]);
    }

    /**
     * A request of the person's on the class, as the server answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function request(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'etag' => '"r4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c"',
            'person' => A::personSummary('signedIn', 'Sample Member'),
            'session' => ['id' => A::id(self::CLASS_WORD), 'etag' => '"rcf884c848f7460625c3cd6bccd942a93"', 'name' => 'Woodshop basics'],
            'amount' => ['amount' => 4250, 'currency' => 'USD'], 'description' => 'Plywood and glue', 'method' => 'paidOut', 'receipts' => [], 'state' => 'waiting',
            'createdAt' => $this->now->format(C::MOMENT), 'endedAt' => null, 'reason' => null, 'approvedAmount' => null, 'earning' => null, 'credit' => null, 'paid' => false, 'voidable' => false, 'endedByIntegrationKey' => null, 'personPayment' => null,
            ...$fields,
        ];
    }

    /**
     * The address of the class's card, or of a page under it.
     *
     * @param  string  $under  The path under the card; empty for the card.
     */
    private static function card(string $under = ''): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).$under;
    }

    /**
     * The path of the person's requests at the API.
     */
    private static function theirs(): string
    {
        return '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests';
    }

    public function test_the_card_lists_the_persons_requests_on_the_class_and_its_options_offer_ask_for_a_reimbursement(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->api->respond('GET', self::theirs(), 200, A::list([
            $this->request('waits'),
            $this->request('declined', ['state' => 'declined', 'reason' => 'The receipt is for a personal purchase.', 'endedAt' => $this->now->format(C::MOMENT), 'description' => 'Hinges']),
        ]));

        $page = $this->get(self::card());

        self::assertPortalPage($page);
        $this->get(self::card('/options'))->assertOk()
            ->assertSee('href="'.self::card('/reimbursements/new').'" data-mh-modal data-mh-target="'.ShowTeachingCard::FOOT.'" data-testid="askReimbursement">Ask for a reimbursement</a>', false);
        $part = InPlace::part((string) $page->getContent(), ShowTeachingCard::REIMBURSEMENTS);
        $this->assertStringContainsString('$42.50', $part);
        $this->assertStringContainsString('Plywood and glue', $part);
        $this->assertStringContainsString('Waiting', $part);
        $this->assertStringContainsString('The receipt is for a personal purchase.', $part);
        $this->assertSame(1, substr_count($part, 'data-testid="withdrawReimbursement"'), 'Withdraw stands beside the one that waits alone.');
        $this->assertStringContainsString('action="'.self::card('/reimbursements/'.A::id('waits')).'"', $part);
        $this->assertSame(A::id(self::CLASS_WORD), $this->api->callsTo('GET', self::theirs())[0]['query']['sessionId'] ?? null, 'The card reads the person\'s own on this class.');
    }

    public function test_a_person_the_class_does_not_name_is_offered_ask_for_a_reimbursement_disabled(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught(false));
        $this->api->respond('GET', self::theirs(), 200, A::list([]));

        $part = InPlace::part((string) $this->get(self::card('/options'))->assertOk()->getContent(), 'cardFoot');

        $this->assertStringContainsString('disabled', $part);
        $this->assertStringContainsString('data-testid="askReimbursement">Ask for a reimbursement', $part);
        $this->assertStringNotContainsString('href="'.self::card('/reimbursements/new').'"', $part);
    }

    public function test_the_form_sends_the_amount_what_for_and_the_receipts_with_its_key_and_lands_in_the_cards_part(): void
    {
        $this->signInTeaching();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $form = $this->get(self::card('/reimbursements/new'))->assertOk();
        $form->assertSeeTextInOrder(['Ask for a reimbursement', 'Woodshop basics', 'Amount', 'What for', 'How you\'re paid back', 'Paid out', 'Credit', 'Receipt', 'Take a picture', '+ Add a picture', 'Send request']);
        $form->assertSee('enctype="multipart/form-data"', false)->assertSee('accept="image/png,image/jpeg,image/webp"', false);
        $this->api->respond('POST', self::theirs(), 201, $this->request('made'));

        $this->call('POST', self::card('/reimbursements'), ['idempotencyKey' => str_repeat('k', 32), 'currency' => 'USD', 'amount' => '42.50', 'description' => 'Plywood and glue', 'method' => 'credit'], [], [
            'receipts' => [0 => ['picture' => UploadedFile::fake()->createWithContent('receipt.png', self::RECEIPT)]],
        ], InPlace::fromModal(self::card()))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());

        $call = $this->api->callsTo('POST', self::theirs())[0];
        $this->assertSame(['amount' => ['amount' => 4250, 'currency' => 'USD'], 'description' => 'Plywood and glue', 'method' => 'credit', 'receiptsBase64' => [base64_encode(self::RECEIPT)], 'sessionId' => A::id(self::CLASS_WORD)], $call['body'], 'The form names the class it was opened from.');
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key'] ?? null);
    }

    public function test_nothing_is_sent_without_a_receipt(): void
    {
        $this->signInTeaching();

        $this->from(self::card('/reimbursements/new'))->post(self::card('/reimbursements'), ['idempotencyKey' => str_repeat('k', 32), 'currency' => 'USD', 'amount' => '42.50', 'description' => 'Plywood'])
            ->assertRedirect(self::card('/reimbursements/new'));

        $this->assertSame([], $this->api->callsTo('POST', self::theirs()));
    }

    public function test_a_refusal_comes_back_to_the_form_in_the_servers_words_with_what_was_typed(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', self::theirs(), 422, A::refusal('fileRefused', 'That receipt can\'t be taken. A receipt is a PNG, JPEG or WebP picture.', ['receiptsBase64.0' => 'That file is not a picture.']));
        $this->from(self::card('/reimbursements/new'))->post(self::card('/reimbursements'), ['idempotencyKey' => str_repeat('k', 32), 'currency' => 'USD', 'amount' => '42.50', 'description' => 'Plywood', 'method' => 'paidOut',
            'receipts' => [0 => ['picture' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4')]],
        ])->assertRedirect(self::card('/reimbursements/new'));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());

        $page = $this->get(self::card('/reimbursements/new'))->assertOk();

        $page->assertSeeText('That receipt can\'t be taken.')->assertSeeText('That file is not a picture.');
        $page->assertSee('value="42.50"', false)->assertSee('value="Plywood"', false);
    }

    public function test_a_receipts_fault_stands_beside_the_row_it_was_chosen_in_and_the_rows_are_kept(): void
    {
        $this->signInTeaching();
        $this->api->respond('POST', self::theirs(), 422, A::refusal('fileRefused', 'That receipt can\'t be taken.', ['receiptsBase64.1' => 'That file is not a picture.']));
        $this->from(self::card('/reimbursements/new'))->post(self::card('/reimbursements'), ['idempotencyKey' => str_repeat('k', 32), 'currency' => 'USD', 'amount' => '42.50', 'description' => 'Plywood', 'method' => 'paidOut',
            'receipts' => [
                0 => ['row' => '1', 'picture' => UploadedFile::fake()->createWithContent('one.png', self::RECEIPT)],
                1 => ['row' => '1'],
                2 => ['row' => '1', 'picture' => UploadedFile::fake()->createWithContent('three.pdf', '%PDF-1.4')],
            ],
        ])->assertRedirect(self::card('/reimbursements/new'));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());

        $html = (string) $this->get(self::card('/reimbursements/new'))->assertOk()->getContent();

        $this->assertStringContainsString('id="askReimbursement-receipts-2-error">That file is not a picture.', $html, 'The second receipt sent came from the third row.');
        $this->assertStringNotContainsString('askReimbursement-receipts-1-error', $html);
        $this->assertSame(3, preg_match_all('#name="receipts\[\d\]\[picture\]"#', $html), 'The three rows are drawn again.');
    }

    public function test_add_a_picture_with_script_off_draws_the_form_again_with_one_row_more_and_sends_nothing(): void
    {
        $this->signInTeaching();
        $this->from(self::card('/reimbursements/new'))->post(self::card('/reimbursements'), ['idempotencyKey' => str_repeat('k', 32), 'currency' => 'USD', 'amount' => '42.50', 'description' => 'Plywood',
            'receipts' => [0 => ['row' => '1']], Repeater::FIELD => 'add receipts',
        ])->assertRedirect(self::card('/reimbursements/new'));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());

        $html = (string) $this->get(self::card('/reimbursements/new'))->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', self::theirs()));
        $this->assertSame(2, preg_match_all('#name="receipts\[\d\]\[picture\]"#', $html));
        $this->assertStringContainsString('value="Plywood"', $html);
    }

    public function test_withdraw_sends_the_requests_tag_and_redraws_the_requests_in_place(): void
    {
        $this->signInTeaching();
        $this->api->respond('DELETE', '/api/v1/reimbursementRequests/'.A::id('waits'), 200, $this->request('waits', ['state' => 'withdrawn']));

        $this->call('DELETE', self::card('/reimbursements/'.A::id('waits')), ['etag' => '"r4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c"'], [], [], InPlace::pressed(ShowTeachingCard::REIMBURSEMENTS, self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());

        $this->assertSame('"r4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c"', $this->api->callsTo('DELETE', '/api/v1/reimbursementRequests/'.A::id('waits'))[0]['headers']['If-Match'] ?? null);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->api->respond('GET', self::theirs(), 200, A::list([$this->request('waits', ['state' => 'withdrawn', 'endedAt' => $this->now->format(C::MOMENT)])]));
        $part = InPlace::part((string) $this->get(self::card(), InPlace::read(ShowTeachingCard::REIMBURSEMENTS))->assertOk()->getContent(), ShowTeachingCard::REIMBURSEMENTS);
        $this->assertStringContainsString('Withdrawn', $part);
        $this->assertStringNotContainsString('data-testid="withdrawReimbursement"', $part);
    }
}
