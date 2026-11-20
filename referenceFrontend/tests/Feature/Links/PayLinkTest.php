<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Services\Checkout\CheckoutSessions;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\CheckoutWayBack;

/**
 * The pages a pay link opens (docs/design.md PAY-24, SEC-32, D130; decision 57 of the phase 2 plan), with
 * the client faked: the landing exchanges the secret and sends the browser on to an address with none,
 * keeping the token apart from a signed-in person's; the case's page shows what is owed and for what; the
 * press starts the checkout of the case's invoices, saving the card; paused and asking a check, the page
 * draws no button; and once the checkout is paid the link's session is ended.
 */
final class PayLinkTest extends CheckoutTestCase
{
    private const string LINK_SECRET = 'aPayLinkSecretOfAtLeastOneHundredTwentyEightBits0123';

    private const string LINK_TOKEN = 'theLinksOwnTokenGivenOnce';

    private string $caseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->caseId = A::id('recoveryCase');
    }

    /**
     * What the exchange of the link answers.
     *
     * @param  string  $type  The link's type.
     * @return array<string, mixed>
     */
    private function exchanged(string $type = 'payOverdue'): array
    {
        return ['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => $type, 'recordId' => $this->caseId];
    }

    /**
     * The case, as readRecoveryCase answers it.
     *
     * @param  int  $owed  What it still owes, in cents.
     * @return array<string, mixed>
     */
    private function recoveryCase(int $owed = 2500): array
    {
        $line = static fn (string $invoice, string $line, int $amount): array => ['invoiceId' => A::id($invoice), 'lineId' => A::id($line), 'words' => 'Monthly membership', 'owed' => ['amount' => $amount, 'currency' => 'USD']];

        return ['id' => $this->caseId, 'etag' => '"rf152edb238471e88fd7decdb8363481d"', 'payer' => A::personSummary('payer', 'Name Never Shown'), 'type' => 'membershipTerm', 'forId' => A::id('membership'), 'words' => 'Monthly membership',
            'cause' => 'tryAgainLater', 'standing' => $owed > 0 ? 'waitingOnMember' : 'recovered', 'openedAt' => A::MOMENT, 'dueOn' => M::DAY,
            'owed' => ['amount' => $owed, 'currency' => 'USD'],
            'lines' => [$line('invoiceOne', 'lineOne', 1500), $line('invoiceOne', 'lineTwo', 500), $line('invoiceTwo', 'lineThree', 500)],
            'charges' => [], 'nextRetryOn' => null, 'held' => false, 'closedAt' => null];
    }

    /**
     * How public checkout stands.
     *
     * @param  string  $state  Open, challenged or paused.
     * @return array<string, mixed>
     */
    private static function guard(string $state = 'open'): array
    {
        return ['etag' => '"r4aacb0d7ced87733082095caed794c85"', 'state' => $state, 'challenge' => $state === 'challenged' ? ['challengeId' => 'challengeOne', 'parameters' => ['siteKey' => 'sample']] : null,
            'pausedAt' => $state === 'paused' ? A::MOMENT : null, 'pauseCause' => $state === 'paused' ? 'byHand' : null];
    }

    /**
     * Keep the link's token in this browser's session, as the landing keeps it.
     */
    private function holdToken(): void
    {
        $this->withSession([LinkTokens::SESSION => ['payOverdue '.$this->caseId => ['token' => self::LINK_TOKEN, 'type' => 'payOverdue', 'recordId' => $this->caseId, 'expiresAt' => time() + 900]]]);
    }

    public function test_the_landing_exchanges_the_secret_and_goes_on_to_an_address_without_it(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, $this->exchanged());

        $landed = $this->get('/pay?link='.self::LINK_SECRET);

        $landed->assertStatus(303)->assertRedirect('/pay/'.$this->caseId)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame(['secret' => self::LINK_SECRET], $this->api->callsTo('POST', '/api/v1/linkExchanges')[0]['body']);
        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session, 'The token is kept.');
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/checkouts'), 'Opening the link does nothing more.');
    }

    public function test_a_link_that_does_not_work_says_so_and_offers_to_sign_in(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 401, A::refusal('linkRefused', 'This link does not work any more.'));

        $this->get('/pay?link='.self::LINK_SECRET)->assertRedirect('/pay/notWorking');

        $this->get('/pay/notWorking')->assertOk()->assertSee('This link does not work any more.')->assertSee('Sign in');
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_a_link_of_another_type_and_a_landing_with_no_secret_lead_to_the_same_page(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, $this->exchanged('stopDonation'));

        $this->get('/pay?link='.self::LINK_SECRET)->assertRedirect('/pay/notWorking');
        $this->get('/pay')->assertRedirect('/pay/notWorking');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/linkExchanges'));
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_the_cases_page_shows_what_is_owed_and_for_what_and_nothing_of_the_person(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::guard());

        $page = $this->get('/pay/'.$this->caseId);

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
        $page->assertSee('Monthly membership')->assertSee('Pay $25.00')->assertSee('action="/pay/'.$this->caseId.'/checkouts"', false)->assertDontSee('Name Never Shown');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function stopped(): array
    {
        return ['paused' => ['paused', 'Payments cannot be accepted here just now.'], 'asking a check' => ['challenged', 'this page cannot show that check yet']];
    }

    #[DataProvider('stopped')]
    public function test_while_public_checkout_cannot_start_the_page_says_so_and_draws_no_button(string $state, string $words): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::guard($state));

        $this->get('/pay/'.$this->caseId)->assertOk()->assertSee($words)->assertDontSee('data-testid="payLinkPay"', false);
    }

    public function test_a_case_paid_already_says_nothing_is_owed(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase(0));

        $this->get('/pay/'.$this->caseId)->assertOk()->assertSee('Nothing is owed on this any more.')->assertDontSee('data-testid="payLinkPay"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/checkoutState'));
    }

    public function test_with_no_token_held_the_page_says_to_open_the_link_again_and_calls_nothing(): void
    {
        $this->get('/pay/'.$this->caseId)->assertOk()->assertSee('Open that link again');
        $this->post('/pay/'.$this->caseId.'/checkouts')->assertRedirect('/pay/'.$this->caseId);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/recoveryCases/'.$this->caseId));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/checkouts'));
    }

    public function test_the_press_starts_the_checkout_of_the_cases_invoices_saving_the_card(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/checkouts', 201, $this->started(true));

        $this->post('/pay/'.$this->caseId.'/checkouts', ['idempotencyKey' => str_repeat('0a', 16)])->assertStatus(303)->assertRedirect('/checkout/'.$this->checkoutId);

        $call = $this->api->callsTo('POST', '/api/v1/checkouts')[0];
        $this->assertSame(['invoiceIds' => [A::id('invoiceOne'), A::id('invoiceTwo')], 'pluginId' => $this->pluginId, 'saveMethod' => true], CheckoutWayBack::without($call['body']));
        $this->assertSame(str_repeat('0a', 16), $call['headers']['Idempotency-Key']);
        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame($this->caseId, $kept[$this->checkoutId]['linkRecordId'] ?? null);
    }

    public function test_the_checkout_page_a_pay_link_leads_to_allows_the_hosts_its_plugin_names(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/checkouts', 201, $this->started(true, 2500, self::fieldsWithHosts()));

        $this->post('/pay/'.$this->caseId.'/checkouts', ['idempotencyKey' => str_repeat('0a', 16)])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertTheCheckoutPageAllowsItsPluginsHosts($this->checkout('open', null, self::fieldsWithHosts(), true));
    }

    public function test_a_refused_start_goes_back_to_the_links_page_in_plain_words(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/checkouts', 503, A::refusal('checkoutPaused', 'Payments cannot be accepted just now.'));

        $this->post('/pay/'.$this->caseId.'/checkouts')->assertRedirect('/pay/'.$this->caseId);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::guard('paused'));

        $this->get('/pay/'.$this->caseId)->assertSee('Payments cannot be accepted just now.');
    }

    public function test_once_its_checkout_is_paid_the_links_session_is_ended_and_its_token_forgotten(): void
    {
        $this->withSession([
            LinkTokens::SESSION => ['payOverdue '.$this->caseId => ['token' => self::LINK_TOKEN, 'type' => 'payOverdue', 'recordId' => $this->caseId, 'expiresAt' => time() + 900]],
        ]);
        $this->keepCheckout(self::fields(), null, $this->caseId);
        $this->api->answer('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $this->checkout('succeeded'));
        $this->api->answer('DELETE', '/api/v1/linkSessions/current', 204, null);

        $this->get('/checkout/'.$this->checkoutId)->assertOk()->assertSee('Paid. Thank you.');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/linkSessions/current'));
        $this->assertSame([], session(LinkTokens::SESSION));
    }
}
