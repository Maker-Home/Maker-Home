<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\CheckoutWayBack;
use Tests\Support\IncludedPages;

/**
 * The pages a pay link opens, with the client faked: the landing exchanges the secret and sends the browser on to an
 * address with none, keeping the token apart from a signed-in person's, the case's page shows what is owed, the press
 * starts the checkout of the case's invoices saving the card, a check is drawn where it can be with Pay disabled until
 * it gives its answer, and once the checkout is paid the link's session is ended (PAY-24, PAY-9, SEC-32).
 */
final class PayLinkTest extends CheckoutTestCase
{
    private const string LINK_SECRET = 'aPayLinkSecretOfAtLeastOneHundredTwentyEightBits0123';

    private const string LINK_TOKEN = 'theLinksOwnTokenGivenOnce';

    /** The challenge's id, as the server gives it. */
    private const string CHALLENGE_ID = 'dGhlQ2hlY2tzT3duSWQ';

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
        $line = static fn (string $invoice, string $line, int $amount): array => ['etag' => '"r9a5c3218986017a169bec4b16f8cc80f"', 'invoiceId' => A::id($invoice), 'lineId' => A::id($line), 'words' => 'Monthly membership', 'owed' => ['amount' => $amount, 'currency' => 'USD']];

        return IncludedPages::fold(['id' => $this->caseId, 'etag' => '"rf152edb238471e88fd7decdb8363481d"', 'payer' => A::personSummary('payer', 'Name Never Shown'), 'type' => 'membershipTerm', 'forId' => A::id('membership'), 'words' => 'Monthly membership',
            'cause' => 'tryAgainLater', 'state' => $owed > 0 ? 'waitingOnMember' : 'recovered', 'openedAt' => A::MOMENT, 'dueOn' => M::DAY,
            'owed' => ['amount' => $owed, 'currency' => 'USD'],
            'lines' => [$line('invoiceOne', 'lineOne', 1500), $line('invoiceOne', 'lineTwo', 500), $line('invoiceTwo', 'lineThree', 500)],
            'charges' => [], 'nextRetryOn' => null, 'held' => false, 'closedAt' => null], ['lines', 'charges']);
    }

    /**
     * How public checkout stands.
     *
     * @param  string  $state  Open, open with a check this page cannot draw (`undrawable`), or paused.
     * @return array<string, mixed>
     */
    private static function guard(string $state = 'open'): array
    {
        return ['etag' => '"r4aacb0d7ced87733082095caed794c85"', 'state' => $state === 'undrawable' ? 'open' : $state, 'challenge' => $state === 'undrawable' ? ['etag' => '"ra43edff1f522cde68577432f7f9088bd"', 'challengeId' => 'challengeOne', 'parameters' => ['siteKey' => 'sample']] : null,
            'pausedAt' => $state === 'paused' ? A::MOMENT : null, 'pauseCause' => $state === 'paused' ? 'byHand' : null];
    }

    /**
     * How public checkout stands while it asks a check, with the challenge the server gave.
     *
     * @param  ?array<string, string>  $parameters  The challenge's parameters; a check's own when null.
     * @return array<string, mixed>
     */
    private static function challenged(?array $parameters = null): array
    {
        return ['etag' => '"re128298a66b0167500cc4c746356eb64"', 'state' => 'open', 'challenge' => ['etag' => '"rddd04016f5a306f4b53e89953c315a61"', 'challengeId' => self::CHALLENGE_ID, 'parameters' => $parameters ?? [
            'scriptUrl' => 'https://checks.example.net/widget/v0/api.js?render=explicit',
            'widgetClass' => 'service-check',
            'renderFunction' => 'checks.render',
            'removeFunction' => 'checks.remove',
            'siteKey' => 'aSiteKey',
            'action' => 'checkout',
            'cData' => 'theChecksOwnId',
        ]], 'pausedAt' => null, 'pauseCause' => null];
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
        $this->api->respond('POST', '/api/v1/linkSessions', 201, $this->exchanged());

        $landed = $this->get('/pay?link='.self::LINK_SECRET);

        $landed->assertStatus(303)->assertRedirect('/pay/'.$this->caseId)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame(['secret' => self::LINK_SECRET], $this->api->callsTo('POST', '/api/v1/linkSessions')[0]['body']);
        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session, 'The token is kept.');
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/checkouts'), 'Opening the link does nothing more.');
    }

    public function test_a_link_that_does_not_work_says_so_at_its_address_and_offers_to_sign_in(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 401, A::refusal('linkRefused', 'This link does not work any more.'));

        $this->get('/pay?link='.self::LINK_SECRET)->assertOk()->assertSee('data-testid="payLinkNotWorking"', false)->assertHeader('Cache-Control', 'no-store, private')->assertSee('This link does not work any more.')->assertSee('Sign in');
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_a_link_of_another_type_and_a_landing_with_no_secret_draw_the_same_page(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 201, $this->exchanged('manageRegistration'));

        $this->get('/pay?link='.self::LINK_SECRET)->assertOk()->assertSee('data-testid="payLinkNotWorking"', false);
        $this->get('/pay')->assertOk()->assertSee('data-testid="payLinkNotWorking"', false);

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/linkSessions'));
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_the_cases_page_shows_what_is_owed_and_for_what_and_nothing_of_the_person(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/checkoutState', 200, self::guard());

        $page = $this->get('/pay/'.$this->caseId);

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
        $page->assertSee('Monthly membership')->assertSee('Pay $25.00')->assertSee('action="/pay/'.$this->caseId.'/checkouts"', false)->assertDontSee('Name Never Shown');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function stopped(): array
    {
        return ['paused' => ['paused', 'Payments cannot be accepted here just now.'], 'asking a check' => ['undrawable', 'this page cannot show that check yet']];
    }

    #[DataProvider('stopped')]
    public function test_while_public_checkout_cannot_start_the_page_says_so_and_draws_no_button(string $state, string $words): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/checkoutState', 200, self::guard($state));

        $this->get('/pay/'.$this->caseId)->assertOk()->assertSee($words)->assertDontSee('data-testid="payLinkPay"', false);
    }

    public function test_a_case_paid_already_says_nothing_is_owed(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase(0));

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
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started(true));

        $this->post('/pay/'.$this->caseId.'/checkouts', ['idempotencyKey' => str_repeat('0a', 16)])->assertStatus(303)->assertRedirect('/checkout/'.$this->checkoutId);

        $call = $this->api->callsTo('POST', '/api/v1/checkouts')[0];
        $this->assertSame(['invoiceIds' => [A::id('invoiceOne'), A::id('invoiceTwo')], 'pluginId' => $this->pluginId, 'saveMethod' => true], CheckoutWayBack::without($call['body']));
        $this->assertSame(str_repeat('0a', 16), $call['headers']['Idempotency-Key']);
        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame($this->caseId, $kept[$this->checkoutId]['linkRecordId'] ?? null);
    }

    public function test_the_links_page_offers_only_the_plugins_that_save_a_card_and_the_press_sends_that_one(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [
            ['id' => $this->pluginId, 'etag' => '"r9a9e6c2f9002b4f02065281e92d972f2"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => true],
            ['id' => A::id('noSaving'), 'etag' => '"r2c902cfef5acb51b7b6cab066862e0ce"', 'name' => 'Sample payments that save nothing', 'presents' => 'fields', 'savesMethod' => false],
        ], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started(true));

        $this->get('/pay/'.$this->caseId)->assertOk()->assertDontSee('Pay with</legend>', false)->assertDontSee('Sample payments that save nothing');
        $this->post('/pay/'.$this->caseId.'/checkouts', ['idempotencyKey' => str_repeat('0a', 16)])->assertRedirect('/checkout/'.$this->checkoutId);

        $body = $this->api->callsTo('POST', '/api/v1/checkouts')[0]['body'];
        $this->assertSame($this->pluginId, $body['pluginId'] ?? null, 'The plugin that saves a card is the one offered and sent.');
        $this->assertTrue($body['saveMethod'] ?? null);
    }

    public function test_the_links_page_and_its_press_ask_the_plugins_offered_for_recurring_charges_since_it_saves_the_card(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started(true));

        $this->get('/pay/'.$this->caseId)->assertOk()->assertSee('<legend class="form-label">Pay with</legend>', false);
        $this->post('/pay/'.$this->caseId.'/checkouts', ['idempotencyKey' => str_repeat('0a', 16), 'pluginId' => ['save' => A::id('secondPlugin')]])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame([['limit' => '200', 'use' => 'recurringCharges'], ['limit' => '200', 'use' => 'recurringCharges']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
        $this->assertSame(A::id('secondPlugin'), $this->api->callsTo('POST', '/api/v1/checkouts')[0]['body']['pluginId'] ?? null);
    }

    public function test_the_checkout_page_a_pay_link_leads_to_allows_the_hosts_its_plugin_names(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started(true, 2500, self::fieldsWithHosts()));

        $this->post('/pay/'.$this->caseId.'/checkouts', ['idempotencyKey' => str_repeat('0a', 16)])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertTheCheckoutPageAllowsItsPluginsHosts($this->checkout('open', null, self::fieldsWithHosts(), true));
    }

    public function test_a_refused_start_goes_back_to_the_links_page_in_plain_words(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', '/api/v1/checkouts', 503, A::refusal('checkoutPaused', 'Payments cannot be accepted just now.'));

        $this->post('/pay/'.$this->caseId.'/checkouts')->assertRedirect('/pay/'.$this->caseId);
        $this->api->respond('GET', '/api/v1/checkoutState', 200, self::guard('paused'));

        $this->get('/pay/'.$this->caseId)->assertSee('Payments cannot be accepted just now.');
    }

    public function test_a_start_whose_answer_did_not_arrive_draws_the_form_again_with_the_key_it_was_sent_under(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', '/api/v1/checkouts', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));
        $key = str_repeat('0b', 16);

        $this->post('/pay/'.$this->caseId.'/checkouts', ['idempotencyKey' => $key])->assertRedirect('/pay/'.$this->caseId);
        $this->api->respond('GET', '/api/v1/checkoutState', 200, self::guard());

        $this->get('/pay/'.$this->caseId)->assertSee('The member system is busy.')->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $this->assertSame($key, $this->api->callsTo('POST', '/api/v1/checkouts')[0]['headers']['Idempotency-Key']);
    }

    public function test_while_a_check_is_asked_the_form_draws_its_widget_from_the_challenge_with_pay_disabled_and_allows_its_host(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/checkoutState', 200, self::challenged());

        $page = $this->get('/pay/'.$this->caseId)->assertOk();

        $html = (string) $page->getContent();
        $this->assertStringContainsString('<div class="service-check" data-mh-challenge="'.self::CHALLENGE_ID.'" data-mh-widget data-mh-widget-script="https://checks.example.net/widget/v0/api.js?render=explicit" data-mh-widget-render="checks.render" data-mh-widget-remove="checks.remove" data-mh-widget-options="{&quot;siteKey&quot;:&quot;aSiteKey&quot;,&quot;action&quot;:&quot;checkout&quot;,&quot;cData&quot;:&quot;theChecksOwnId&quot;}"', $html);
        $this->assertStringNotContainsString('checks.example.net/widget/v0/api.js?render=explicit" defer', $html, 'The kit loads the service\'s script; the page names it only on the widget.');
        $this->assertMatchesRegularExpression('#<script src="/assets/widgets\.js\?v=\d+" defer></script>\s+<script src="/assets/challenge\.js\?v=\d+" defer></script>#', $html);
        $this->assertStringContainsString('name="challengeAnswer" value="" data-mh-challenge-answer="'.self::CHALLENGE_ID.'"', $html);
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary w-100"\s+disabled data-mh-challenge-send="'.self::CHALLENGE_ID.'"\s+data-testid="payLinkPay">#', $html);
        $page->assertSee('This check needs JavaScript.')->assertDontSee('this page cannot show that check yet');
        $policy = (string) $page->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self' https://checks.example.net;", $policy);
        $this->assertStringContainsString("frame-src 'self' https://checks.example.net;", $policy);
        $this->assertStringNotContainsString('unsafe', $policy);
    }

    public function test_while_public_checkout_is_open_no_check_is_drawn_and_the_policy_stays_strict(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/checkoutState', 200, self::guard());

        $page = $this->get('/pay/'.$this->caseId)->assertOk()->assertDontSee('data-mh-challenge', false)->assertDontSee('disabled', false);

        $this->assertSame(ContentSecurityHeaders::POLICY, $page->headers->get('Content-Security-Policy'));
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function undrawable(): array
    {
        $good = ['scriptUrl' => 'https://checks.example.net/widget/v0/api.js', 'widgetClass' => 'service-check', 'renderFunction' => 'checks.render', 'siteKey' => 'aSiteKey'];

        return [
            'a plain address' => [['scriptUrl' => 'http://checks.example.net/api.js'] + $good],
            'an address with a port' => [['scriptUrl' => 'https://checks.example.net:8443/api.js'] + $good],
            'an address with a fragment' => [['scriptUrl' => 'https://checks.example.net/api.js#x'] + $good],
            'no function that draws it' => [array_diff_key($good, ['renderFunction' => true])],
            'a function not of its form' => [['renderFunction' => 'checks.render()'] + $good],
            'no class' => [array_diff_key($good, ['widgetClass' => true])],
            'a class not of its form' => [['widgetClass' => 'a" onclick="x'] + $good],
            'a name that is not one' => [$good + ['data-x' => 'y']],
            'a name that takes the callback' => [$good + ['callback' => 'theirs']],
        ];
    }

    /**
     * @param  array<string, string>  $parameters  The challenge's parameters.
     */
    #[DataProvider('undrawable')]
    public function test_a_check_this_page_cannot_draw_safely_is_not_drawn_and_allows_no_host(array $parameters): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/checkoutState', 200, self::challenged($parameters));

        $page = $this->get('/pay/'.$this->caseId)->assertOk()->assertSee('this page cannot show that check yet')->assertDontSee('data-mh-challenge', false);

        $this->assertSame(ContentSecurityHeaders::POLICY, $page->headers->get('Content-Security-Policy'));
    }

    public function test_the_press_sends_the_answer_the_widget_gave_with_the_start_of_the_checkout(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', '/api/v1/checkouts', 201, $this->started(true));

        $this->post('/pay/'.$this->caseId.'/checkouts', ['idempotencyKey' => str_repeat('0a', 16), 'challengeAnswer' => self::CHALLENGE_ID.'.0.aToken.FromTheWidget'])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(self::CHALLENGE_ID.'.0.aToken.FromTheWidget', $this->api->callsTo('POST', '/api/v1/checkouts')[0]['body']['challengeAnswer'] ?? null);
    }

    public function test_an_answer_that_did_not_pass_goes_back_to_the_page_which_draws_a_fresh_check(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/recoveryCases/'.$this->caseId, 200, $this->recoveryCase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', '/api/v1/checkouts', 422, A::refusal('challengeNeeded', 'Complete the check, then press Pay again.'));

        $this->post('/pay/'.$this->caseId.'/checkouts', ['challengeAnswer' => self::CHALLENGE_ID.'.aStaleToken'])->assertRedirect('/pay/'.$this->caseId);
        $this->api->respond('GET', '/api/v1/checkoutState', 200, self::challenged());

        $this->get('/pay/'.$this->caseId)->assertSee('Complete the check, then press Pay again.')->assertSee('data-mh-challenge="'.self::CHALLENGE_ID.'"', false);
    }

    public function test_once_its_checkout_is_paid_the_links_session_is_ended_and_its_token_forgotten(): void
    {
        $this->withSession([
            LinkTokens::SESSION => ['payOverdue '.$this->caseId => ['token' => self::LINK_TOKEN, 'type' => 'payOverdue', 'recordId' => $this->caseId, 'expiresAt' => time() + 900]],
        ]);
        $this->keepCheckout(self::fields(), null, $this->caseId);
        $this->api->respond('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $this->checkout('succeeded'));
        $this->api->respond('DELETE', '/api/v1/linkSessions/current', 204, null);

        $this->get('/checkout/'.$this->checkoutId)->assertOk()->assertSee('Paid. Thank you.');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/linkSessions/current'));
        $this->assertSame([], session(LinkTokens::SESSION));
    }
}
