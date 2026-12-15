<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Http\Middleware\RespondToModal;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The section Reimbursements of the member's Billing (docs/design.md PAY-74, PAY-78), with the client faked: it
 * lists the person's own requests, newest first, each with its amount, what it was for with its class, its way,
 * where it stands and the reason, and Withdraw beside one that waits; Ask for a reimbursement opens the one form,
 * which names no class from here, sends the way chosen and the receipt for the person signed in, and comes back to
 * the section; nothing is sent without a way; and Withdraw redraws the section in place.
 */
final class BillingReimbursementsTest extends CheckoutTestCase
{
    /** A small PNG picture's bytes, as a receipt photographed. */
    private const string RECEIPT = "\x89PNG\r\n\x1A\n receipt";

    /** The page. */
    private const string PAGE = 'http://localhost/portal/payments';

    /**
     * The member's requests at the API.
     */
    private function theirs(): string
    {
        return '/api/v1/people/'.$this->personId.'/reimbursementRequests';
    }

    /**
     * A request of the member's as the API answers it, waiting, naming no class.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function request(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'etag' => '"r5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e"',
            'person' => A::personSummary('signedIn', 'Sample Member'), 'session' => null,
            'amount' => ['amount' => 2899, 'currency' => 'USD'], 'description' => 'Filament for the printers', 'method' => 'paidOut', 'receipts' => [], 'state' => 'waiting',
            'createdAt' => A::MOMENT, 'endedAt' => null, 'reason' => null, 'approvedAmount' => null, 'earning' => null, 'credit' => null, 'paid' => false, 'voidable' => false, 'endedByIntegrationKey' => null, 'personPayment' => null,
            ...$fields,
        ];
    }

    /**
     * Script what the page reads but the reimbursements: an account that owes nothing, with no invoice, payment or card.
     */
    private function scriptPage(): void
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $person = '/api/v1/people/'.$this->personId;
        $this->api->respond('GET', $person.'/account', 200, ['personId' => $this->personId, 'etag' => '"rd528b4dfdd572742dd755cb7f4403be3"', 'legacySubscriptions' => [], 'billingDay' => null,
            'nextCharge' => null, 'owed' => $money(0), 'overdue' => $money(0), 'inCredit' => $money(0), 'savedMethod' => null, 'things' => []]);
        $this->api->respond('GET', $person.'/invoices', 200, A::list([]));
        $this->api->respond('GET', $person.'/payments', 200, A::list([]));
        $this->api->respond('GET', $person.'/paymentMethods', 200, A::list([]));
    }

    public function test_the_section_lists_the_persons_requests_newest_first_with_withdraw_beside_one_that_waits(): void
    {
        $this->signInAsMember();
        $this->scriptPage();
        $this->api->respond('GET', $this->theirs(), 200, A::list([
            $this->request('older', ['state' => 'declined', 'reason' => 'A personal purchase.', 'endedAt' => A::MOMENT, 'description' => 'Hinges',
                'session' => ['id' => A::id('woodshop'), 'etag' => '"rcf884c848f7460625c3cd6bccd942a93"', 'name' => 'Woodshop basics']]),
            $this->request('newer', ['method' => 'credit']),
        ]));

        $page = $this->get('/portal/payments');

        self::assertPortalPage($page);
        $part = InPlace::part((string) $page->getContent(), ShowPayments::REIMBURSEMENTS);
        $this->assertMatchesRegularExpression('/\$28\.99.*Filament for the printers.*Credit.*Waiting.*Hinges, Woodshop basics.*Paid out.*Declined.*A personal purchase\./s', $part, 'Newest first, each with what it was for, its class, its way and where it stands.');
        $this->assertSame(1, substr_count($part, 'data-testid="withdrawReimbursement"'), 'Withdraw stands beside the one that waits alone.');
        $this->assertStringContainsString('action="'.self::PAGE.'/reimbursements/'.A::id('newer').'"', $part);
        $this->assertStringContainsString('href="'.self::PAGE.'/reimbursements/new" data-mh-modal="" data-mh-target="'.ShowPayments::REIMBURSEMENTS.'" data-testid="askReimbursement">Ask for a reimbursement</a>', $part);
        $this->assertSame(['limit' => '25'], $this->api->callsTo('GET', $this->theirs())[0]['query'], 'Billing reads all of the person\'s own, of every class and none.');
    }

    public function test_the_form_names_no_class_and_sends_the_way_and_the_receipt_for_the_person_signed_in(): void
    {
        $this->signInAsMember();
        $form = $this->get(self::PAGE.'/reimbursements/new')->assertOk();
        $form->assertSeeTextInOrder(['Ask for a reimbursement', 'Paid back for something you bought for the space', 'Amount', 'What for', 'How you\'re paid back', 'Paid out', 'Credit', 'Receipt', 'Send request']);
        $form->assertSee('enctype="multipart/form-data"', false)->assertSee('name="method" value="credit"', false);
        $this->api->respond('POST', $this->theirs(), 201, $this->request('made', ['method' => 'credit']));

        $this->call('POST', self::PAGE.'/reimbursements', ['idempotencyKey' => str_repeat('b', 32), 'currency' => 'USD', 'amount' => '28.99', 'description' => 'Filament for the printers', 'method' => 'credit'], [], [
            'receipts' => [0 => ['picture' => UploadedFile::fake()->createWithContent('receipt.png', self::RECEIPT)]],
        ], InPlace::fromModal(self::PAGE))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);

        $call = $this->api->callsTo('POST', $this->theirs())[0];
        $this->assertSame(['amount' => ['amount' => 2899, 'currency' => 'USD'], 'description' => 'Filament for the printers', 'method' => 'credit', 'receiptsBase64' => [base64_encode(self::RECEIPT)]], $call['body'], 'From Billing the ask names no class.');
        $this->assertSame(str_repeat('b', 32), $call['headers']['Idempotency-Key'] ?? null);
    }

    public function test_nothing_is_sent_without_a_way(): void
    {
        $this->signInAsMember();

        $this->from(self::PAGE.'/reimbursements/new')->post(self::PAGE.'/reimbursements', ['idempotencyKey' => str_repeat('b', 32), 'currency' => 'USD', 'amount' => '28.99', 'description' => 'Filament',
            'receipts' => [0 => ['picture' => UploadedFile::fake()->createWithContent('receipt.png', self::RECEIPT)]],
        ])->assertRedirect(self::PAGE.'/reimbursements/new');

        $this->assertSame([], $this->api->callsTo('POST', $this->theirs()));
        $this->get(self::PAGE.'/reimbursements/new')->assertOk()->assertSeeText('Choose Paid out or Credit.');
    }

    public function test_withdraw_sends_the_requests_tag_and_redraws_the_section_in_place(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/reimbursementRequests/'.A::id('newer'), 200, $this->request('newer', ['state' => 'withdrawn']));

        $this->call('DELETE', self::PAGE.'/reimbursements/'.A::id('newer'), ['etag' => '"r5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e"'], [], [], InPlace::pressed(ShowPayments::REIMBURSEMENTS, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);

        $this->assertSame('"r5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e"', $this->api->callsTo('DELETE', '/api/v1/reimbursementRequests/'.A::id('newer'))[0]['headers']['If-Match'] ?? null);
        $this->scriptPage();
        $this->api->respond('GET', $this->theirs(), 200, A::list([$this->request('newer', ['state' => 'withdrawn', 'endedAt' => A::MOMENT])]));
        $part = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPayments::REIMBURSEMENTS))->assertOk()->getContent(), ShowPayments::REIMBURSEMENTS);
        $this->assertStringContainsString('Withdrawn', $part);
        $this->assertStringNotContainsString('data-testid="withdrawReimbursement"', $part);
    }
}
