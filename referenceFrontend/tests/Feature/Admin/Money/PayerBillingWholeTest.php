<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Http\Controllers\SignIn\SignOut;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\PersonSections;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\ItemAnswers as I;

/**
 * The Billing section of a payer's page shows their billing whole, as the member's own Billing page does (docs/design.md
 * PAY-32, ADM-2), with the client faked: the summary with what is overdue, the credit and the next charge's
 * lines, the saved card, the recurring items, the invoices, the payments and the failed payments still open,
 * each row a link to its admin page; a list the caller may not see says so in its card's place, a list
 * not given otherwise says so in its card, and the rest of the section stands. The saved card, the
 * invoices and the payments come with the account and the recurring items with the person, as includes;
 * the open cases are read beside the account. The account not given is drawn in the section in the
 * server's words, and nothing that waits on it is read.
 */
final class PayerBillingWholeTest extends AdminScreenTestCase
{
    /** An admin who reads a payer's money. */
    private const array TREASURER = ['money.billingRun.view', 'money.account.chargeDue', 'money.membershipRenewal.delete', 'money.membershipRenewal.edit', 'money.account.view', 'members.person.view', 'members.personPhoto.view', 'members.membership.view', 'members.freeMonthGrant.view',
        'money.invoice.view', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.paymentMethod.view', 'members.recurringItem.view', 'money.recoveryCase.view'];

    /** The page's address. */
    private const string PAGE = '/admin/people/{payer}';

    /** What each list's card says where the caller may not see it, by the list's path, in the order the tab reads them. */
    private const array WITHHELD = [
        'paymentMethods' => "You can't see their saved card.",
        'recurringItems' => "You can't see their recurring items.",
        'invoices' => "You can't see their invoices.",
        'payments' => "You can't see their payments.",
        'recoveryCases' => "You can't see their failed payments.",
    ];

    public function test_the_summary_shows_what_is_overdue_the_credit_and_each_line_of_the_next_charge(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(['overdue' => M::money(700), 'inCredit' => M::money(0), 'nextCharge' => ['dueOn' => '2030-02-15', 'lines' => [
            self::chargeLine('Sample Plan dues', 5000), self::chargeLine('Sample Cubby', 1250),
        ], 'tax' => M::money(0), 'taxes' => [], 'total' => M::money(6250)]]);

        $page = $this->tab();

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="recordAside"', 'Owed now', '$15.00', 'Overdue', '$7.00', 'Credit', 'None', 'Next charge', '$62.50 on', 'Sample Plan dues', '$50.00', 'Sample Cubby', '$12.50'], false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="nextChargeLine"'));
    }

    public function test_the_next_charge_names_each_of_its_taxes_with_its_amount_and_draws_none_without(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(['nextCharge' => ['dueOn' => '2030-02-15', 'lines' => [self::chargeLine('Sample Plan dues', 5000)], 'tax' => M::money(375),
            'taxes' => [['name' => 'State', 'amount' => M::money(300)], ['name' => 'County', 'amount' => M::money(75)]], 'total' => M::money(5375)]]);

        $page = $this->tab();

        $page->assertSeeInOrder(['Owed now', 'Next charge', 'Sample Plan dues', 'Includes', 'State $3.00', 'County $0.75']);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="nextChargeTax"'));
        $this->assertSame(1, substr_count((string) $page->getContent(), 'Includes'), 'One label stands before the taxes.');

        $this->scriptPayer(['nextCharge' => ['dueOn' => '2030-02-15', 'lines' => [self::chargeLine('Sample Plan dues', 5000)], 'tax' => M::money(0), 'taxes' => [], 'total' => M::money(5000)]]);
        $this->tab()->assertDontSee('data-testid="nextChargeTaxes"', false)->assertDontSee('Includes');
    }

    public function test_the_credit_shows_its_amount(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer();

        $this->tab()->assertSee('<dd data-testid="inCredit"><a href="#billing">$20.00</a></dd>', false);
    }

    public function test_the_saved_card_shows_its_hints_and_that_it_runs_out_before_the_next_renewal(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: ['paymentMethods' => [self::method(['runsOutBeforeNextRenewal' => true])]]);

        $page = $this->tab();

        $page->assertSeeInOrder(['Saved card', 'Visa ending in 4242', 'Saved with samplePay', 'Expires 08/2099', 'Runs out before the next renewal.']);
        $page->assertDontSee('No saved card.')->assertDontSee(A::id('method'));
    }

    public function test_a_saved_card_that_lasts_says_nothing_of_running_out_and_none_saved_says_so(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: ['paymentMethods' => [self::method()]]);
        $this->tab()->assertSee('Visa ending in 4242')->assertDontSee('Runs out before the next renewal.');

        $this->scriptPayer();
        $this->tab()->assertSee('No saved card.');
    }

    public function test_the_recurring_items_ended_ones_included_each_link_to_their_admin_page(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: ['recurringItems' => [
            I::holding('holding', 'payer', 'Sample Payer'),
            I::holding('oldHolding', 'payer', 'Sample Payer', ['etag' => '"r442e2c70656157cebe341b1baf5fdb41"', 'item' => ['id' => A::id('shelf'), 'etag' => '"r98722a02cfd2ae5ea040b00767701797"', 'name' => 'Sample Shelf', 'donation' => false], 'unit' => null, 'state' => 'ended', 'paidThrough' => '2029-12-31']),
        ]]);

        $page = $this->tab();

        $page->assertSeeInOrder(['Recurring items', 'Storage bin', '14, Rack B', 'Active', 'Sample Shelf', 'Ended', '31 Dec 2029']);
        $page->assertSee('href="http://localhost/admin/store/recurring/'.A::id('holding').'"', false)
            ->assertSee('href="http://localhost/admin/store/recurring/'.A::id('oldHolding').'"', false);
    }

    public function test_the_invoices_and_payments_each_link_to_their_admin_page_with_the_legal_name_they_keep(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: [
            'invoices' => [
                M::invoice('invoice', ['etag' => '"r254686257367c461eb08efe47a521d1e"', 'state' => 'partPaid', 'overdue' => true, 'total' => M::money(1500), 'owed' => M::money(900)]),
                M::invoice('named', ['etag' => '"r3406a16c80674d381997333444a2ca70"', 'reference' => 'I-NAMED', 'state' => 'paid', 'owed' => M::money(0), 'raisedFor' => ['id' => A::id('payer'), 'etag' => '"rff66b7195ce9117c5a6e90664e41ae3c"', 'legalName' => 'Sample Legal Payer']]),
            ],
            'payments' => [
                M::payment('payment', ['method' => 'cash', 'refunded' => M::money(1000)]),
                M::payment('namedPayment', ['reference' => 'P-NAMED', 'payerLegalName' => 'Sample Legal Payer', 'awaitingDecision' => true]),
            ],
        ]);

        $page = $this->tab();

        $page->assertSeeInOrder(['Invoices', 'I-INVOIC', '$15.00', '$9.00', 'Partially paid', 'Overdue', 'I-NAMED', 'Billed to Sample Legal Payer', 'Paid']);
        $page->assertSeeInOrder(['Payments', 'P-PAYMEN', 'Cash', '$50.00', '$10.00', 'P-NAMED', 'Waiting for a decision', 'Billed to Sample Legal Payer', 'Card or online', '$50.00']);
        foreach (['invoices/'.A::id('invoice'), 'invoices/'.A::id('named'), 'payments/'.A::id('payment'), 'payments/'.A::id('namedPayment')] as $path) {
            $page->assertSee('href="http://localhost/admin/'.$path.'"', false);
        }
    }

    public function test_the_failed_payments_are_drawn_where_one_is_open_and_absent_without(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: ['recoveryCases' => [B::recoveryCase('case', ['standing' => 'waitingOnMember', 'owed' => M::money(5000)])]]);

        $page = $this->tab();

        $page->assertSeeInOrder(['Failed payments', 'Sample Plan dues', '$50.00', 'Waiting on member']);
        $page->assertSee('href="http://localhost/admin/recoveryCases/'.A::id('case').'"', false);

        $this->scriptPayer();
        $this->tab()->assertDontSee('Failed payments')->assertDontSee('data-testid="payerFailedPayments"', false);
    }

    public function test_each_list_the_caller_may_not_see_says_so_in_its_place_and_the_rest_of_the_section_stands(): void
    {
        $this->signInHolding(self::TREASURER);

        foreach (self::WITHHELD as $withheld => $words) {
            $this->scriptPayer(lists: self::everyList(), refused: [$withheld => [403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'money.invoice.view')]]);

            $section = PersonPageAnswers::section((string) $this->tab()->assertOk()->getContent(), PersonSections::BILLING);

            $this->assertStringContainsString(e($words), $section);
            $this->assertStringNotContainsString('You can&#039;t do that', $section);
            foreach (['data-testid="billedThings"', 'data-testid="billedThing"'] as $shown) {
                $this->assertStringContainsString($shown, $section);
            }
            foreach (self::WITHHELD as $other => $otherWords) {
                if ($other !== $withheld) {
                    $this->assertStringNotContainsString(e($otherWords), $section);
                    $this->assertStringContainsString(self::shownOf($other), $section);
                }
            }
            $this->assertStringNotContainsString(self::shownOf($withheld), $section);
        }
    }

    #[DataProvider('everyListPath')]
    public function test_a_list_refused_otherwise_is_drawn_in_the_servers_words_in_its_card_and_the_rest_of_the_section_stands(string $refused, string $card): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: self::everyList(), refused: [$refused => [503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.')]]);

        $html = (string) $this->tab()->assertOk()->getContent();

        // The open cases are a list of their own; every other list comes with the account or the person, and one not given says so in the include's words.
        $words = $refused === 'recoveryCases' ? 'The member system is busy. Try again in a minute.' : IncludeStatus::Failed->sentence();
        $this->assertStringContainsString($words, self::card($html, $card), 'The words of what was not given stand in the card.');
        $this->assertStringNotContainsString(self::shownOf($refused), $html, 'The card\'s rows are absent.');
        $this->assertStringNotContainsString(e(self::WITHHELD[$refused]), $html);
        $this->assertStringContainsString('data-testid="billedThing"', $html);
        foreach (array_keys(self::WITHHELD) as $other) {
            if ($other !== $refused) {
                $this->assertStringContainsString(self::shownOf($other), $html, $other.' stands.');
            }
        }
    }

    /**
     * Each list the tab reads, with the test id of the card that draws it.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function everyListPath(): array
    {
        return [
            'saved card' => ['paymentMethods', 'savedCard'],
            'recurring items' => ['recurringItems', 'payerRecurring'],
            'invoices' => ['invoices', 'payerInvoices'],
            'payments' => ['payments', 'payerPayments'],
            'failed payments' => ['recoveryCases', 'payerFailedPayments'],
        ];
    }

    public function test_overdue_and_credit_both_read_none_at_zero(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(['overdue' => M::money(0), 'inCredit' => M::money(0)]);

        $this->tab()->assertSee('<dd data-testid="overdue"><a href="#billing">None</a></dd>', false)->assertSee('<dd data-testid="inCredit"><a href="#billing">None</a></dd>', false);
    }

    public function test_invoices_and_payments_cut_at_the_page_say_so_and_link_to_their_whole_list(): void
    {
        $this->signInHolding([...self::TREASURER, 'money.invoice.view']);
        $this->scriptPayer(lists: self::everyList(), cursors: ['invoices' => 'nextInvoices', 'payments' => 'nextPayments']);

        $page = $this->tab();

        $page->assertSee('Older invoices are not shown here.')->assertSee('Older payments are not shown here.');
        $page->assertSee('href="http://localhost/admin/invoices?personId='.A::id('payer').'" data-testid="theirInvoices"', false);
        $page->assertSee('href="http://localhost/admin/payments?personId='.A::id('payer').'" data-testid="theirPayments"', false);

        $this->scriptPayer(lists: self::everyList());
        $this->tab()->assertDontSee('data-testid="moreInvoices"', false)->assertDontSee('data-testid="morePayments"', false)
            ->assertDontSee('data-testid="theirInvoices"', false)->assertDontSee('data-testid="theirPayments"', false);
    }

    public function test_recurring_items_cut_at_the_page_say_more_are_not_shown(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: self::everyList(), cursors: ['recurringItems' => 'nextItems']);
        $this->tab()->assertSee('More recurring items are not shown here.');

        $this->scriptPayer(lists: self::everyList());
        $this->tab()->assertDontSee('More recurring items are not shown here.');
    }

    public function test_the_lists_come_with_the_account_and_the_person_and_the_cases_are_read_once_with_the_open_standings(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: self::everyList());

        $this->tab()->assertOk();

        $payer = '/api/v1/people/'.A::id('payer');
        foreach (B::payerLists() as $path) {
            $this->assertCount(str_ends_with($path, '/recoveryCases') ? 1 : 0, $this->api->callsTo('GET', $path), $path.' comes with the account or the person, but for the open cases.');
        }
        $this->assertSame(['limit' => '50', 'standing' => 'retrying,waitingOnMember,withAdmins'], $this->api->callsTo('GET', $payer.'/recoveryCases')[0]['query']);
        $this->assertSame([['include' => 'paymentMethods,invoices,payments']], array_column($this->api->callsTo('GET', $payer.'/account'), 'query'));
        $this->assertStringContainsString('recurringItems', $this->api->callsTo('GET', $payer)[0]['query']['include']);
    }

    public function test_the_page_reads_the_person_with_the_items_then_the_account_with_its_lists_and_the_cases_then_the_membership_then_its_plan(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: self::everyList());
        $this->api->answer('GET', '/api/v1/memberships/'.A::id('membership'), 200, ['freeMonthsLeft' => 2] + B::membership());
        $this->api->fallback('GET', '/api/v1/plans/'.A::id('plan'), 200, I::plan('plan', 'Sample Plan'));

        $this->tab()->assertOk();

        $payer = '/api/v1/people/'.A::id('payer');
        $this->assertSame([
            'GET /api/v1/tokens/current',
            'GET /api/v1/organization',
            'GET '.$payer,
            'GET '.$payer.'/account',
            'GET '.$payer.'/recoveryCases',
            'GET /api/v1/memberships/'.A::id('membership'),
            'GET /api/v1/plans/'.A::id('plan'),
        ], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls));
        $this->assertSame([
            ['readOrganization', 'readPerson'],
            ['readAccount', 'listPersonRecoveryCases'],
            ['readMembership'],
            ['readPlan'],
        ], $this->api->sentTogether);
    }

    /**
     * An account refused to a caller who holds its permission, and one whose read failed.
     *
     * @return array<string, array{0: int, 1: string}>
     */
    public static function accountsNotGiven(): array
    {
        return [
            'refused at the records' => [404, 'notFound'],
            'failed' => [503, 'unavailable'],
        ];
    }

    #[DataProvider('accountsNotGiven')]
    public function test_an_account_not_given_to_a_caller_who_holds_its_permission_has_nothing_that_waits_on_it_read(int $status, string $code): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: self::everyList());
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/account', $status, A::refusal($code, 'The account could not be read.'));

        $html = (string) $this->tab()->assertOk()->getContent();

        $this->assertStringContainsString('The account could not be read.', $html);
        $this->assertStringContainsString('data-testid="accountRefused"', $html);
        $this->assertStringContainsString('<dd data-testid="owed">Not shown</dd>', $html, 'The Summary says the money is not shown.');
        foreach (B::payerLists() as $path) {
            $this->assertCount(str_ends_with($path, '/recoveryCases') ? 1 : 0, $this->api->callsTo('GET', $path), $path.' comes with the account or the person; the open cases are read beside the account and not drawn.');
        }
        $this->assertStringNotContainsString('data-testid="payerFailedPayments"', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/memberships/'.A::id('membership')), 'Nothing that waits on the account is read.');
    }

    public function test_the_presses_of_what_is_billed_are_unchanged_beside_the_new_cards(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer(lists: self::everyList());

        $html = (string) $this->tab()->getContent();

        $this->assertSame(1, substr_count($html, 'data-testid="billByInvoice"'));
        $this->assertStringContainsString('action="http://localhost/admin/people/'.A::id('payer').'/billing/memberships/'.A::id('membership').'/byInvoice" data-mh-target="billedList personSummary"', $html);
        $this->assertSame(0, preg_match_all('#<form(?![^>]*id="'.SignOut::FORM_ID.'")[^>]*>#', self::after(PersonPageAnswers::section($html, PersonSections::BILLING), 'data-testid="payerRecurring"')), 'The new cards have no press.');
    }

    /**
     * Open the page.
     *
     * @return TestResponse<Response>
     */
    private function tab(): TestResponse
    {
        return $this->get(str_replace('{payer}', A::id('payer'), self::PAGE));
    }

    /**
     * Script the payer's person, account and membership reads, and the five lists.
     *
     * @param  array<string, mixed>  $account  Fields of the account over the usual ones.
     * @param  array<string, list<array<string, mixed>>>  $lists  The items of each list, by its path's last part; empty where not named.
     * @param  array<string, array{0: int, 1: array<string, mixed>}>  $refused  The refusal of each list refused, by its path's last part.
     * @param  array<string, string>  $cursors  The cursor of the next page of each list that has one, by its path's last part.
     */
    private function scriptPayer(array $account = [], array $lists = [], array $refused = [], array $cursors = []): void
    {
        $person = '/api/v1/people/'.A::id('payer');
        $this->api->fallback('GET', $person, 200, A::person('payer', 'Sample Payer'));
        $this->api->fallback('GET', $person.'/account', 200, ['etag' => '"r4a814ebb12548d0b152eac4981502492"', ...M::account(), 'things' => [B::billedThing()], ...$account]);
        $this->api->fallback('GET', '/api/v1/memberships/'.A::id('membership'), 200, B::membership());
        foreach (array_keys(self::WITHHELD) as $list) {
            [$status, $body] = $refused[$list] ?? [200, A::list($lists[$list] ?? [], $cursors[$list] ?? null)];
            $this->api->fallback('GET', $person.'/'.$list, $status, $body);
        }
    }

    /**
     * One of each list's rows.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function everyList(): array
    {
        return [
            'paymentMethods' => [self::method()],
            'recurringItems' => [I::holding('holding', 'payer', 'Sample Payer')],
            'invoices' => [M::invoice('invoice')],
            'payments' => [M::payment('payment')],
            'recoveryCases' => [B::recoveryCase('case')],
        ];
    }

    /**
     * What the tab draws of a list's one row from {@see self::everyList()}.
     *
     * @param  string  $list  The list's path's last part.
     */
    private static function shownOf(string $list): string
    {
        return match ($list) {
            'paymentMethods' => 'Visa ending in 4242',
            'recurringItems' => 'Storage bin',
            'invoices' => 'I-INVOIC',
            'payments' => 'P-PAYMEN',
            default => 'href="http://localhost/admin/recoveryCases/'.A::id('case').'"',
        };
    }

    /**
     * One card of the page, by its test id: from its opening to the next card's.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  The card's test id.
     */
    private static function card(string $html, string $testid): string
    {
        $card = self::after($html, 'data-testid="'.$testid.'"');
        $next = strpos($card, '<section', 1);

        return $next === false ? $card : substr($card, 0, $next);
    }

    /**
     * The page from a mark on.
     *
     * @param  string  $html  The page.
     * @param  string  $mark  Where to start.
     */
    private static function after(string $html, string $mark): string
    {
        $at = strpos($html, $mark);
        self::assertNotFalse($at, 'The mark is on the page.');

        return substr($html, $at);
    }

    /**
     * A line of the next charge.
     *
     * @param  string  $words  What it says.
     * @param  int  $cents  What it comes to.
     * @return array<string, mixed>
     */
    private static function chargeLine(string $words, int $cents): array
    {
        return ['type' => 'membershipTerm', 'forId' => A::id('membership'), 'words' => $words, 'beforeTax' => M::money($cents), 'priceChanges' => [], 'tax' => M::money(0), 'taxes' => [], 'total' => M::money($cents), 'termStartsOn' => null, 'termEndsOn' => null];
    }

    /**
     * The payer's saved card.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    private static function method(array $fields = []): array
    {
        return ['id' => A::id('method'), 'etag' => '"ra5b2c7d17d467cda89ee16d5783053f9"', 'personId' => A::id('payer'), 'plugin' => ['id' => 'samplePay', 'etag' => '"rc4efb7e785badabb7f70137fe9339638"', 'name' => 'samplePay'], 'type' => 'card', 'brand' => 'Visa', 'lastFour' => '4242',
            'expiryMonth' => 8, 'expiryYear' => 2099, 'savedAt' => A::MOMENT, 'runsOutBeforeNextRenewal' => false, ...$fields];
    }
}
