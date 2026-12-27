<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\IncludedPages;

/**
 * The Approved and Paid tabs of the treasurer's page of instructor pay, with the client faked: the cards of what each
 * instructor is owed, Record payment's form sending the lines ticked, each refusal drawn in the form, a payment's own
 * page, Void, both disabled with their words, and the task of instructor pay leading to its tab (INS-6).
 */
final class InstructorPayApprovedPaidTest extends AdminScreenTestCase
{
    /** The treasurer's permissions for instructor pay. */
    private const array TREASURER = ['money.personEarning.view', 'money.personPayment.view', 'money.personEarning.approve', 'money.personEarning.correct', 'money.personPayment.create', 'money.personPayment.void'];

    /** What is owed, on the API. */
    private const string DUE = '/api/v1/personPaymentsDue';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/reimbursementRequests', 200, A::list([]));
    }

    /** The payments, on the API. */
    private const string PAYMENTS = '/api/v1/personPayments';

    /**
     * A line as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields that differ from an approved pay line of a flat fee.
     * @return array<string, mixed>
     */
    private static function line(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"',
            'person' => ['id' => A::id('instructor'), 'etag' => '"r629a19f285e160960c2251905c46908e"', 'name' => 'Sample Instructor'],
            'session' => ['id' => A::id('laser'), 'etag' => '"re50bb2fb35a2339fec3b1facc308632c"', 'name' => 'Laser engraver basics'],
            'reimbursementRequest' => null,
            'type' => 'pay',
            'amount' => ['amount' => 5000, 'currency' => 'USD'],
            'corrects' => null,
            'reason' => null,
            'details' => [
                'terms' => ['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null],
                'scheduledSeconds' => 10800, 'taughtSeconds' => 9000, 'headCount' => 12,
                'feesCollected' => ['amount' => 48000, 'currency' => 'USD'], 'percent' => 100,
            ],
            'state' => 'approved',
            'payment' => null,
            ...$fields,
        ];
    }

    /**
     * What one instructor is owed, as the API answers it.
     *
     * @param  string  $word  The word the instructor's id is made from.
     * @param  string  $name  Their name.
     * @param  int  $amount  The server's total, in cents.
     * @param  list<array<string, mixed>>  $lines  The lines.
     * @return array<string, mixed>
     */
    private static function due(string $word, string $name, int $amount, array $lines): array
    {
        return ['etag' => '"rb5b43a9a307499f19bb871f46b5e99dd"', 'person' => ['id' => A::id($word), 'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"', 'name' => $name], 'amount' => ['amount' => $amount, 'currency' => 'USD'], 'payable' => $amount > 0, 'earnings' => $lines];
    }

    /**
     * A payment as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields that differ from a payment by check that stands.
     * @return array<string, mixed>
     */
    private static function payment(string $word, array $fields = []): array
    {
        return IncludedPages::fold([
            'id' => A::id($word),
            'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"',
            'person' => ['id' => A::id('instructor'), 'etag' => '"r629a19f285e160960c2251905c46908e"', 'name' => 'Sample Instructor'],
            'method' => 'check',
            'reference' => '1042',
            'paidOn' => '2030-01-15',
            'note' => 'Handed over at the shop.',
            'amount' => ['amount' => 7500, 'currency' => 'USD'],
            'earnings' => [self::line('pay', ['state' => 'paid', 'payment' => ['id' => A::id($word), 'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"', 'paidOn' => '2030-01-15']])],
            'recordedAt' => A::MOMENT,
            'recordedBy' => A::personSummary('treasurer', 'Sample Treasurer'),
            'recordedByIntegrationKey' => null,
            'void' => null,
            ...$fields,
        ], ['earnings']);
    }

    /**
     * The form's address with the lines ticked.
     *
     * @param  list<string>  $words  The words the lines' ids are made from.
     */
    private static function form(array $words): string
    {
        return '/admin/instructor-pay/instructors/'.A::id('instructor').'/payment?'.http_build_query(['earnings' => array_map(A::id(...), $words)]);
    }

    public function test_the_approved_tab_draws_a_card_for_each_instructor_with_the_servers_total(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $this->api->respond('GET', self::DUE, 200, ['items' => [
            self::due('instructor', 'Sample Instructor', 7500, [self::line('pay'), self::line('weld', ['session' => ['id' => A::id('weld'), 'etag' => '"rfa818b059322f2e069071d4e38a1c594"', 'name' => 'Welding one'], 'amount' => ['amount' => 2500, 'currency' => 'USD']])]),
        ], 'nextCursor' => null, 'previousCursor' => null]);

        $page = $this->get('/admin/instructor-pay/approved');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['>Waiting<', '>Approved<', '>Paid<'], false);
        $page->assertSeeInOrder(['Sample Instructor', '$75.00', 'Pay', 'Class', 'Worked from', 'Amount',
            'Laser engraver basics', 'Flat fee: $50.00 for the class', '$50.00', 'Welding one', '$25.00',
            'Owed in all:', '$75.00', 'The payment is the total of the lines ticked.', 'Record payment']);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('instructor').'"', false)->assertSee('id="earning-'.A::id('weld').'"', false);
        $page->assertSee('name="earnings[]" value="'.A::id('pay').'" checked', false)->assertSee('The payment is the total of the lines ticked.');
        $page->assertSee('<form method="get" action="http://localhost/admin/instructor-pay/instructors/'.A::id('instructor').'/payment" id="pay-'.A::id('instructor').'-USD" data-mh-modal data-mh-target="approvedList">', false);
        $this->assertMatchesRegularExpression('/value="'.A::id('weld').'" checked(="")?\s+form="pay-'.A::id('instructor').'-USD"/', (string) $page->getContent());
    }

    public function test_the_approved_tab_reads_what_is_owed_to_its_last_page(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $this->api->respond('GET', self::DUE, 200, ['items' => [self::due('instructor', 'Sample Instructor', 5000, [self::line('pay')])], 'nextCursor' => 'pageTwo', 'previousCursor' => null]);
        $this->api->respond('GET', self::DUE, 200, ['items' => [self::due('second', 'Second Instructor', 2500, [self::line('weld', ['session' => ['id' => A::id('weld'), 'etag' => '"rfa818b059322f2e069071d4e38a1c594"', 'name' => 'Welding one'], 'amount' => ['amount' => 2500, 'currency' => 'USD']])])], 'nextCursor' => null, 'previousCursor' => 'pageOne']);

        $page = $this->get('/admin/instructor-pay/approved');

        $page->assertOk()->assertSeeInOrder(['Sample Instructor', 'Second Instructor']);
        $this->assertSame([['limit' => '200'], ['cursor' => 'pageTwo', 'limit' => '200']], array_column($this->api->callsTo('GET', self::DUE), 'query'));
    }

    public function test_a_card_whose_total_is_not_above_nothing_offers_no_record_payment(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::DUE, 200, ['items' => [
            self::due('instructor', 'Sample Instructor', -500, [self::line('fix', ['type' => 'correction', 'corrects' => A::id('old'), 'reason' => 'A seat was refunded.', 'amount' => ['amount' => -500, 'currency' => 'USD'], 'details' => null])]),
        ], 'nextCursor' => null, 'previousCursor' => null]);

        $page = $this->get('/admin/instructor-pay/approved');

        $page->assertSee('Nothing to pay: the lines come to -$5.00.')->assertSee('A seat was refunded.');
        $page->assertDontSee('data-testid="recordPayment"', false)->assertDontSee('name="earnings[]"', false)->assertDontSee('The payment is the total of the lines ticked.');
    }

    public function test_record_payment_lists_the_lines_ticked_sends_them_and_the_card_leaves_the_tab(): void
    {
        $this->signInHolding(self::TREASURER);
        $owed = self::due('instructor', 'Sample Instructor', 10000, [self::line('pay'), self::line('weld', ['session' => ['id' => A::id('weld'), 'etag' => '"rfa818b059322f2e069071d4e38a1c594"', 'name' => 'Welding one'], 'amount' => ['amount' => 2500, 'currency' => 'USD']]), self::line('lathe', ['session' => ['id' => A::id('lathe'), 'etag' => '"r0339bf410b0c89ba8c3fe2c9d5327ace"', 'name' => 'Lathe safety'], 'amount' => ['amount' => 2500, 'currency' => 'USD']])]);
        $this->api->respond('GET', self::DUE, 200, ['items' => [$owed], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('GET', self::DUE, 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $form = self::form(['pay', 'lathe']);

        $shown = $this->get($form);

        $shown->assertSee('Pay Sample Instructor')->assertSeeInOrder(['Laser engraver basics: $50.00', 'Lathe safety: $25.00', 'Method', 'Check', 'Bank transfer', 'Cash', 'Reference', 'Check number or transfer reference', 'Date paid', 'Note', 'Record']);
        $shown->assertDontSee('Welding one')->assertDontSee('$100.00');
        $this->assertMatchesRegularExpression('/name="paidOn"\s+value="\d{4}-\d{2}-\d{2}"/', (string) $shown->getContent(), 'Date paid starts at today.');

        $again = $this->sendThroughReauthentication('POST', self::PAYMENTS, 201, self::payment('paid'), $form, 'POST',
            '/admin/instructor-pay/instructors/'.A::id('instructor').'/payments',
            ['earningIds' => [A::id('pay'), A::id('lathe')], 'method' => 'check', 'reference' => '1042', 'paidOn' => '2030-01-20', 'note' => '', 'idempotencyKey' => str_repeat('b', 32)], 'recordPersonPayment', []);

        $sent = $this->api->callsTo('POST', self::PAYMENTS);
        $this->assertSame(['personId' => A::id('instructor'), 'earningIds' => [A::id('pay'), A::id('lathe')], 'method' => 'check', 'paidOn' => '2030-01-20', 'reference' => '1042'], $sent[1]['body']);
        $this->assertSame(str_repeat('b', 32), $sent[1]['headers']['Idempotency-Key']);
        $again->assertRedirect('/admin/instructor-pay/approved');
        $this->get('/admin/instructor-pay/approved')->assertSee('Payment recorded')->assertSee('Nobody is owed anything.')->assertDontSee('data-testid="dueCard"', false);
    }

    public function test_record_payment_sends_the_same_key_again_after_an_answer_whose_outcome_is_unknown(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::DUE, 200, ['items' => [self::due('instructor', 'Sample Instructor', 5000, [self::line('pay')])], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('POST', self::PAYMENTS, 503, A::refusal('unavailable', 'The member system is not answering. It may have been saved: look before you send it again.'));
        $form = self::form(['pay']);
        $key = str_repeat('c', 32);
        $this->travelTo(new \DateTimeImmutable('2030-01-20T15:00:00Z'));
        $this->assertMatchesRegularExpression('/name="paidOn"\s+value="2030-01-20"/', (string) $this->get($form)->getContent());

        $this->from($form)->post('/admin/instructor-pay/instructors/'.A::id('instructor').'/payments', ['earningIds' => [A::id('pay')], 'method' => 'cash', 'paidOn' => '2030-01-15', 'idempotencyKey' => $key])
            ->assertRedirect($form);

        $this->get($form)->assertSee('name="idempotencyKey" value="'.$key.'"', false);
    }

    /**
     * The refusals of recordPersonPayment a page draws: each one's status, its answer, the lines the
     * server owes once it has refused (a line it refused is not among them), and where each field
     * it names is drawn: `left` above the lines, for a line that has left the list, or `field` beside a
     * field of the form.
     *
     * @return array<string, array{int, array<string, mixed>, list<string>, ?string}>
     */
    public static function refusals(): array
    {
        return [
            'a line paid already' => [409, A::refusal('earningNotPayable', 'Some of these lines cannot be paid.', ['earningIds.1' => 'This line is paid already.']), ['pay', 'lathe'], 'left'],
            'nothing owed' => [409, A::refusal('nothingOwed', 'These lines total nothing, so there is nothing to pay.'), ['pay', 'weld', 'lathe'], null],
            'a line not found' => [422, A::refusal('unknownReference', 'Some of those lines were not found.', ['earningIds.0' => 'No such line.']), ['weld', 'lathe'], 'left'],
            'a field at fault' => [400, A::refusal('invalidArgument', 'Check the reference.', ['reference' => 'A check and a transfer carry their reference.']), ['pay', 'weld', 'lathe'], 'field'],
        ];
    }

    /**
     * @param  array<string, mixed>  $refusal
     * @param  list<string>  $owedAfter
     */
    #[DataProvider('refusals')]
    public function test_each_refusal_of_record_payment_is_drawn_in_its_form_in_the_servers_words(int $status, array $refusal, array $owedAfter, ?string $where): void
    {
        $this->signInHolding(self::TREASURER);
        $line = static fn (string $word): array => self::line($word, ['session' => ['id' => A::id($word), 'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"', 'name' => 'Class '.$word], 'amount' => ['amount' => 2500, 'currency' => 'USD']]);
        $this->api->respond('GET', self::DUE, 200, ['items' => [self::due('instructor', 'Sample Instructor', 5000, array_map($line, $owedAfter))], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('POST', self::PAYMENTS, $status, $refusal);
        $form = self::form(['pay', 'weld', 'lathe']);

        $this->from($form)->post('/admin/instructor-pay/instructors/'.A::id('instructor').'/payments', ['earningIds' => [A::id('pay'), A::id('weld'), A::id('lathe')], 'method' => 'check', 'paidOn' => '2030-01-15', 'idempotencyKey' => str_repeat('d', 32)])
            ->assertRedirect($form);

        $page = $this->get($form);
        $page->assertSee('data-testid="refusal"', false)->assertSee($refusal['error']['message'])->assertDontSee('A developer\'s message the page never shows.');
        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        foreach ((array) $refusal['error']['fields'] as $field => $words) {
            if ($where === 'left') {
                $this->assertStringContainsString('A line ticked is left out: '.$words, (string) $document->querySelector('[data-testid="lineLeftOut"]')?->textContent);
                foreach ($document->querySelectorAll('[data-testid="paidLine"]') as $drawn) {
                    $this->assertStringNotContainsString($words, (string) $drawn->textContent, 'A fault is never drawn beside another line.');
                }
            } else {
                $page->assertSee($words);
                $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="personPayment-'.$field.'"/', (string) $page->getContent());
            }
        }
    }

    public function test_a_fault_of_a_line_still_owed_is_drawn_beside_that_line(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::DUE, 200, ['items' => [self::due('instructor', 'Sample Instructor', 7500, [self::line('pay'), self::line('lathe', ['session' => ['id' => A::id('lathe'), 'etag' => '"r0339bf410b0c89ba8c3fe2c9d5327ace"', 'name' => 'Lathe safety']])])], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('POST', self::PAYMENTS, 409, A::refusal('earningNotPayable', 'Some of these lines cannot be paid.', ['earningIds.2' => 'This line is for another person.']));
        $form = self::form(['pay', 'weld', 'lathe']);

        $this->from($form)->post('/admin/instructor-pay/instructors/'.A::id('instructor').'/payments', ['earningIds' => [A::id('pay'), A::id('weld'), A::id('lathe')], 'method' => 'check', 'paidOn' => '2030-01-15', 'idempotencyKey' => str_repeat('d', 32)]);

        $lines = HTMLDocument::createFromString((string) $this->get($form)->getContent(), LIBXML_NOERROR)->querySelectorAll('[data-testid="paidLine"]');
        $this->assertStringNotContainsString('This line is for another person.', (string) $lines->item(0)?->textContent);
        $this->assertStringContainsString('Lathe safety', (string) $lines->item(1)?->textContent);
        $this->assertStringContainsString('This line is for another person.', (string) $lines->item(1)?->textContent);
    }

    public function test_after_an_unknown_outcome_that_recorded_the_payment_the_form_says_the_lines_are_no_longer_owed(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::DUE, 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('POST', self::PAYMENTS, 503, A::refusal('unavailable', 'The member system is not answering. It may have been saved: look before you send it again.'));
        $form = self::form(['pay']);

        $this->from($form)->post('/admin/instructor-pay/instructors/'.A::id('instructor').'/payments', ['earningIds' => [A::id('pay')], 'method' => 'cash', 'paidOn' => '2030-01-15', 'idempotencyKey' => str_repeat('a', 32)])
            ->assertRedirect($form);

        $page = $this->get($form);
        $page->assertSee('The lines ticked are no longer owed.')->assertSee('href="http://localhost/admin/instructor-pay/paid?personId='.A::id('instructor').'"', false);
        $page->assertDontSee('No line is ticked.')->assertDontSee('data-testid="recordPersonPaymentForm"', false);
    }

    public function test_record_payment_opens_only_for_a_person_who_may_manage_instructor_pay(): void
    {
        $this->signInHolding(['money.personEarning.view', 'money.personPayment.view']);
        $this->api->fallback('GET', self::DUE, 200, ['items' => [self::due('instructor', 'Sample Instructor', 5000, [self::line('pay')])], 'nextCursor' => null, 'previousCursor' => null]);

        $this->get(self::form(['pay']))->assertSee('You do not have permission to do that.')->assertDontSee('data-testid="recordPersonPaymentForm"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::DUE));
    }

    public function test_the_paid_tab_lists_the_payments_and_a_row_opens_its_payment(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::PAYMENTS, 200, A::list([
            self::payment('paid'),
            self::payment('cash', ['person' => ['id' => A::id('second'), 'etag' => '"re4690f72c6f7bdf87ed75f585d1195e0"', 'name' => 'Second Instructor'], 'method' => 'cash', 'reference' => null, 'paidOn' => '2030-01-10', 'amount' => ['amount' => 4000, 'currency' => 'USD']]),
        ], 'nextPayments'));
        $this->api->respond('GET', self::PAYMENTS.'/'.A::id('paid'), 200, self::payment('paid'));

        $page = $this->get('/admin/instructor-pay/paid');

        $page->assertSeeInOrder(['Person', 'Date paid', 'Method', 'Reference', 'Amount',
            'Sample Instructor', '15 Jan 2030', 'Check', '1042', '$75.00',
            'Second Instructor', '10 Jan 2030', 'Cash', '—', '$40.00']);
        $page->assertSee('href="http://localhost/admin/instructor-pay/payments/'.A::id('paid').'" data-mh-modal="" data-mh-target="paidList"', false);
        $page->assertSee('href="http://localhost/admin/instructor-pay/paid?cursor=nextPayments" rel="next" data-testid="nextPage" data-mh-target="listBar listResults"', false);

        $shown = $this->get('/admin/instructor-pay/payments/'.A::id('paid'));
        $shown->assertSee('Payment to Sample Instructor')->assertSeeInOrder(['Date paid', '15 Jan 2030', 'Method', 'Check', 'Reference', '1042', 'Amount', '$75.00',
            'Note', 'Handed over at the shop.', 'Recorded by', 'Sample Treasurer', 'Class', 'Worked from', 'Amount', 'Laser engraver basics', 'Flat fee: $50.00 for the class', '$50.00']);
    }

    public function test_the_paid_tabs_bar_draws_instructor_and_paid_and_an_instructors_link_sets_instructor(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::PAYMENTS, 200, A::list([self::payment('paid')]));
        $this->api->respond('GET', self::PAYMENTS, 200, A::list([self::payment('paid')], 'more'));

        $bare = $this->get('/admin/instructor-pay/paid')->assertSee('href="http://localhost/admin/instructor-pay/paid?personId='.A::id('instructor').'" data-mh-target="listBar listResults"', false);
        $page = $this->get('/admin/instructor-pay/paid?personId='.A::id('instructor').'&from=2030-01-01&until=2030-01-31');

        foreach (['personId' => 'Person', 'from' => 'Paid'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', (string) $bare->getContent(), $label.' is on the bar from the start.');
        }
        $page->assertSee('data-testid="pill-personId"', false)->assertSee('>Paid: ', false)->assertDontSee('data-testid="instructorFilter"', false)->assertDontSee('Show every payment');
        $page->assertSee('href="http://localhost/admin/instructor-pay/paid?personId='.A::id('instructor').'&amp;from=2030-01-01&amp;until=2030-01-31&amp;cursor=more"', false);
        $this->assertSame(['personId' => A::id('instructor'), 'from' => '2030-01-01', 'until' => '2030-01-31', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PAYMENTS)[1]['query']);
    }

    public function test_void_sends_the_reason_and_the_payment_reads_as_voided_and_offers_nothing(): void
    {
        $this->signInHolding(self::TREASURER);
        $voided = self::payment('paid', ['void' => ['reason' => 'Recorded twice.', 'voidedAt' => A::MOMENT, 'voidedBy' => A::personSummary('treasurer', 'Sample Treasurer'), 'voidedByIntegrationKey' => null]]);
        $this->api->respond('GET', self::PAYMENTS, 200, A::list([self::payment('paid')]));
        $this->api->respond('GET', self::PAYMENTS.'/'.A::id('paid'), 200, self::payment('paid'));
        $this->api->respond('GET', self::PAYMENTS, 200, A::list([$voided]));
        $form = '/admin/instructor-pay/payments/'.A::id('paid').'/void?personId='.A::id('instructor');

        $this->get('/admin/instructor-pay/paid?personId='.A::id('instructor'))->assertSee('href="http://localhost'.str_replace('&', '&amp;', $form).'" data-mh-modal="" data-mh-target="paidList"', false);
        $shown = $this->get($form);
        $shown->assertSee('Void the payment to Sample Instructor')->assertSee('The payment is kept, marked void, and its lines are owed again.')
            ->assertSeeInOrder(['Person', 'Sample Instructor', 'Amount', '$75.00', 'Laser engraver basics: $50.00', 'Reason', 'Void']);
        $shown->assertSee('<input type="hidden" name="personId" value="'.A::id('instructor').'">', false);

        $path = self::PAYMENTS.'/'.A::id('paid').'/void';
        $again = $this->sendThroughReauthentication('POST', $path, 201, $voided, $form, 'POST', '/admin/instructor-pay/payments/'.A::id('paid').'/void',
            ['reason' => 'Recorded twice.', 'personId' => A::id('instructor'), 'idempotencyKey' => str_repeat('e', 32)], 'voidPersonPayment', ['personPaymentId' => A::id('paid')]);

        $sent = $this->api->callsTo('POST', $path);
        $this->assertSame(['reason' => 'Recorded twice.'], $sent[1]['body']);
        $this->assertSame(str_repeat('e', 32), $sent[1]['headers']['Idempotency-Key']);
        $again->assertRedirect('/admin/instructor-pay/paid?personId='.A::id('instructor'));
        $page = $this->get('/admin/instructor-pay/paid?personId='.A::id('instructor'));
        $page->assertSee('Payment voided')->assertSee('Voided')->assertSee('Voided by Sample Treasurer: Recorded twice.');
        $page->assertDontSee('data-testid="void"', false);
    }

    public function test_a_void_the_server_refuses_is_drawn_in_its_modal_in_the_servers_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $voided = self::payment('paid', ['void' => ['reason' => 'Recorded twice.', 'voidedAt' => A::MOMENT, 'voidedBy' => A::personSummary('second', 'Second Treasurer'), 'voidedByIntegrationKey' => null]]);
        $this->api->respond('POST', self::PAYMENTS.'/'.A::id('paid').'/void', 409, A::refusal('paymentVoided', 'This payment is voided already.'));
        $this->api->respond('GET', self::PAYMENTS.'/'.A::id('paid'), 200, $voided);
        $form = '/admin/instructor-pay/payments/'.A::id('paid').'/void';

        $this->from($form)->post($form, ['reason' => 'Wrong instructor.', 'idempotencyKey' => str_repeat('f', 32)])->assertRedirect($form);

        $page = $this->get($form);
        $page->assertSee('data-testid="refusal"', false)->assertSee('This payment is voided already.')->assertSee('Voided by Second Treasurer: Recorded twice.');
        $page->assertDontSee('data-testid="voidPersonPaymentForm"', false);
    }

    public function test_the_void_form_opened_for_a_payment_voided_already_draws_it_voided_and_no_form(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::PAYMENTS.'/'.A::id('paid'), 200, self::payment('paid', ['void' => ['reason' => 'Recorded twice.', 'voidedAt' => A::MOMENT, 'voidedBy' => null, 'voidedByIntegrationKey' => null]]));

        $page = $this->get('/admin/instructor-pay/payments/'.A::id('paid').'/void');

        $page->assertSee('This payment is voided already.')->assertSee('Voided: Recorded twice.')->assertDontSee('data-testid="voidPersonPaymentForm"', false)->assertDontSee('name="reason"', false);
    }

    public function test_a_double_press_of_void_sends_the_one_key_its_form_carries(): void
    {
        $this->signInHolding(self::TREASURER);
        $voided = self::payment('paid', ['void' => ['reason' => 'Recorded twice.', 'voidedAt' => A::MOMENT, 'voidedBy' => null, 'voidedByIntegrationKey' => null]]);
        $this->api->respond('GET', self::PAYMENTS.'/'.A::id('paid'), 200, self::payment('paid'));
        $this->api->fallback('POST', self::PAYMENTS.'/'.A::id('paid').'/void', 201, $voided);
        $form = '/admin/instructor-pay/payments/'.A::id('paid').'/void';

        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $this->get($form)->getContent(), $drawn), 'The form carries its key.');
        $key = $drawn[1] ?? '';
        foreach ([1, 2] as $press) {
            $this->from($form)->post($form, ['reason' => 'Recorded twice.', 'idempotencyKey' => $key])->assertRedirect('/admin/instructor-pay/paid');
        }

        $sent = $this->api->callsTo('POST', self::PAYMENTS.'/'.A::id('paid').'/void');
        $this->assertCount(2, $sent);
        $this->assertSame([$key, $key], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $sent), 'Both presses carry the one key, so the server voids once and answers the repeat with the first void.');
    }

    public function test_record_payment_and_void_are_drawn_disabled_with_their_words_without_the_permission(): void
    {
        $this->signInHolding(['money.personEarning.view', 'money.personPayment.view']);
        $this->api->respond('GET', self::DUE, 200, ['items' => [self::due('instructor', 'Sample Instructor', 5000, [self::line('pay')])], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('GET', self::PAYMENTS, 200, A::list([self::payment('paid')]));

        $approved = (string) $this->get('/admin/instructor-pay/approved')->getContent();
        $paid = (string) $this->get('/admin/instructor-pay/paid')->getContent();

        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary" disabled(="")? title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="recordPayment">#', $approved);
        $this->assertStringNotContainsString('/payment"', $approved);
        $this->assertMatchesRegularExpression('#value="'.A::id('pay').'" checked(="")?\s+form="pay-'.A::id('instructor').'-USD"\s+disabled#', $approved);
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary btn-sm" disabled(="")? title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="void">#', $paid);
        $this->assertStringNotContainsString('/void"', $paid);
        $this->assertControlsDisabledNotLeftOut('/admin/instructor-pay/approved', [PermissionKey::MoneyPersonEarningView, PermissionKey::MoneyPersonPaymentView], function (): void {
            $this->api->respond('GET', self::DUE, 200, ['items' => [self::due('instructor', 'Sample Instructor', 5000, [self::line('pay')])], 'nextCursor' => null, 'previousCursor' => null]);
        });
        $this->assertControlsDisabledNotLeftOut('/admin/instructor-pay/paid', [PermissionKey::MoneyPersonEarningView, PermissionKey::MoneyPersonPaymentView], function (): void {
            $this->api->respond('GET', self::PAYMENTS, 200, A::list([self::payment('paid')]));
        });
    }

    public function test_the_empty_tabs_say_so(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::DUE, 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('GET', self::PAYMENTS, 200, A::list([]));

        $this->get('/admin/instructor-pay/approved')->assertSee('Nobody is owed anything.');
        $this->get('/admin/instructor-pay/paid')->assertSee('No payments recorded.');
    }

    public function test_the_task_says_where_its_line_stands_and_leads_to_its_tab(): void
    {
        $this->signInHolding(self::TREASURER);
        $item = static fn (string $word, string $status): array => [
            'id' => A::id('item'.$word),
            'etag' => '"r17c932f4646ad209ec641eb0556be9f0"', 'taskListKey' => 'instructorPay', 'record' => ['type' => 'personEarning', 'id' => A::id($word), 'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"'],
            'person' => A::personSummary('instructor', 'Sample Instructor'), 'since' => A::MOMENT, 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null,
            'personEarning' => ['session' => ['id' => A::id('laser'), 'etag' => '"re50bb2fb35a2339fec3b1facc308632c"', 'name' => 'Laser engraver basics'], 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'state' => $status],
            'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null,
        ];
        $this->api->respond('GET', '/api/v1/taskLists/instructorPay/tasks', 200, A::list([$item('waits', 'waiting'), $item('owed', 'approved')]));

        $page = $this->get('/admin/task-lists/instructorPay');

        $page->assertSeeInOrder(['Sample Instructor: $50.00 for Laser engraver basics, waiting for approval', 'Sample Instructor: $50.00 for Laser engraver basics, approved, not paid']);
        $page->assertSee('href="http://localhost/admin/instructor-pay#earning-'.A::id('waits').'" data-testid="itemLeadsTo"', false);
        $page->assertSee('href="http://localhost/admin/instructor-pay/approved#earning-'.A::id('owed').'" data-testid="itemLeadsTo"', false);
    }
}
