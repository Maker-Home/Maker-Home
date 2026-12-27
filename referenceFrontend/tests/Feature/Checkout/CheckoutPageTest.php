<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Contracts\RandomSource;
use App\Http\Controllers\Checkout\ShowCheckout;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Http\Middleware\StartBrowserSession;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\CheckoutWait;
use App\Services\Checkout\CheckoutWords;
use App\Support\SystemRandomSource;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\IncludedPages;
use Tests\Support\MemoryLogger;

/**
 * The checkout page and its routes, with the client faked: each state the checkout stands in, the completion that
 * passes the fields' entry on unread with the secret this session holds, the retry, the two addresses a company's page
 * comes back to, the plugin's script served from here, and a checkout of another session answered as one that does not
 * exist (PAY-2, SEC-18, SEC-19).
 */
final class CheckoutPageTest extends CheckoutTestCase
{
    /**
     * The checkout page's path.
     */
    private function path(): string
    {
        return '/checkout/'.$this->checkoutId;
    }

    /**
     * The checkout's path at the API.
     */
    private function api(): string
    {
        return '/api/v1/checkouts/'.$this->checkoutId;
    }

    public function test_an_open_checkout_of_fields_mounts_the_plugins_script_from_here_and_allows_only_the_hosts_it_names(): void
    {
        $presentation = self::fields(['js.pay.example.com'], [['url' => 'https://js.pay.example.com/v3.js', 'integrity' => 'sha384-outsideValue']]);
        $this->keepCheckout($presentation);
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script(['script' => [], 'frame' => ['frames.pay.example.com'], 'connect' => [], 'image' => [], 'style' => [], 'font' => []]));

        $page = $this->get($this->path());

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $html = (string) $page->getContent();
        $this->assertStringContainsString('src="/checkout/plugins/'.$this->pluginId.'/script.js" integrity="sha384-sampleIntegrityValueOfTheScript"', $html);
        $this->assertStringContainsString('src="https://js.pay.example.com/v3.js"  integrity="sha384-outsideValue" crossorigin="anonymous"', $html);
        $this->assertStringContainsString('<title>Payment · Sample organization</title>', $html, 'The title ends with the organization\'s name from its setting.');
        $this->assertStringContainsString('<span class="mh-header__name">Sample organization</span>', $html);
        $this->assertStringContainsString('data-mh-checkout-fields', $html);
        $this->assertStringContainsString('autocomplete="off"', $html);
        $this->assertStringContainsString('Pay $25.00', $html);
        $this->assertStringNotContainsString(self::SECRET, $html, 'The browser never holds the secret.');
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        $policy = (string) $page->headers->get(ContentSecurityHeaders::HEADER);
        $this->assertStringContainsString("script-src 'self' https://js.pay.example.com;", $policy);
        $this->assertStringContainsString("frame-src 'self' https://frames.pay.example.com;", $policy);
        $this->assertStringContainsString("connect-src 'self';", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
        $this->assertSame([['secret' => self::SECRET]], array_map(static fn (array $call): array => $call['query'], $this->api->callsTo('GET', $this->api())));
    }

    public function test_a_member_signed_in_sees_the_checkout_in_the_members_layout_and_a_visitor_in_the_public_one(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script());

        $visitor = $this->get($this->path());

        $visitor->assertOk()->assertSee('data-testid="publicNavigation"', false)->assertDontSee('data-testid="portalNavigation"', false);

        $this->signInAsMember();
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script());

        $member = $this->get($this->path());

        $member->assertOk()->assertSee('data-testid="portalNavigation"', false)->assertDontSee('data-testid="publicNavigation"', false);
        $member->assertSee('data-mh-checkout-fields', false)->assertSee('/assets/checkout.js', false);
    }

    public function test_a_checkout_whose_plugin_names_a_nonce_attribute_gets_a_new_nonce_in_its_policy_and_on_each_outside_script(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->instance(RandomSource::class, new SystemRandomSource);
        $presentation = [...self::fieldsWithHosts(), 'nonceAttribute' => 'data-csp-nonce', 'scripts' => [
            ['url' => 'https://js.pay.example.com/v1/pay.js', 'integrity' => null],
            ['url' => 'https://js.pay.example.com/v1/fields.js', 'integrity' => 'sha384-outsideValue'],
        ]];
        $this->keepCheckout($presentation);
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open', null, $presentation));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script(self::SCRIPT_HOSTS));

        $nonces = [];
        foreach ([1, 2] as $load) {
            $page = $this->get($this->path())->assertOk();
            $policy = (string) $page->headers->get(ContentSecurityHeaders::HEADER);
            $this->assertSame(1, preg_match("#script-src 'self' https://js\.pay\.example\.com 'nonce-([A-Za-z0-9+/]{22}==)';#", $policy, $found));
            $nonce = $found[1] ?? '';
            $this->assertSame(
                str_replace(["script-src 'self' https://js.pay.example.com;", "style-src 'self' https://css.pay.example.com;"], ["script-src 'self' https://js.pay.example.com 'nonce-{$nonce}';", "style-src 'self' https://css.pay.example.com 'nonce-{$nonce}';"], self::PLUGIN_POLICY),
                $policy,
                'The nonce is named in script-src and style-src, and nothing else changes.',
            );
            $this->assertStringNotContainsString('unsafe-inline', $policy);
            $html = (string) $page->getContent();
            $quoted = preg_quote($nonce, '#');
            $this->assertMatchesRegularExpression('#<script src="https://js\.pay\.example\.com/v1/pay\.js"\s+nonce="'.$quoted.'" data-csp-nonce="'.$quoted.'"\s+defer></script>#', $html);
            $this->assertMatchesRegularExpression('#<script src="https://js\.pay\.example\.com/v1/fields\.js"\s+integrity="sha384-outsideValue" crossorigin="anonymous"\s+nonce="'.$quoted.'" data-csp-nonce="'.$quoted.'"\s+defer></script>#', $html);
            $this->assertSame(4, substr_count($html, $nonce), 'Each outside script carries it twice, and the frontend\'s own scripts none.');
            $this->assertStringNotContainsString($nonce, (string) json_encode($this->app->make(Session::class)->all()), 'The session keeps no nonce.');
            $nonces[] = $nonce;
        }

        $this->assertNotSame($nonces[0], $nonces[1], 'Every answer has a nonce of its own.');
        foreach ($nonces as $nonce) {
            $this->assertStringNotContainsString($nonce, (string) json_encode($log->entries()), 'No nonce is logged.');
        }
    }

    public function test_a_checkout_whose_plugin_names_no_nonce_attribute_gets_no_nonce_and_the_policy_it_always_had(): void
    {
        $this->keepCheckout(self::fieldsWithHosts());

        $this->assertTheCheckoutPageAllowsItsPluginsHosts($this->checkout('open', null, self::fieldsWithHosts()));

        $html = (string) $this->get($this->path())->getContent();
        $this->assertStringContainsString('src="https://js.pay.example.com/v1/pay.js"', $html);
        $this->assertStringNotContainsString('nonce', $html);
    }

    public function test_a_nonce_attribute_that_is_not_a_data_name_is_never_written_and_no_nonce_is_made(): void
    {
        $presentation = [...self::fieldsWithHosts(), 'nonceAttribute' => 'onload="alert(1)" data-x'];
        $this->keepCheckout($presentation);

        $this->assertTheCheckoutPageAllowsItsPluginsHosts($this->checkout('open', null, $presentation));

        $html = (string) $this->get($this->path())->getContent();
        $this->assertStringNotContainsString('onload', $html);
        $this->assertStringNotContainsString('nonce', $html);
    }

    public function test_the_way_back_every_plugin_is_given_is_the_two_paths_the_frontend_serves_and_registers(): void
    {
        $this->assertSame('/checkout/return', CheckoutStarts::RETURN_PATH, 'The server registers this path for every frontend with a key.');
        $this->assertSame('/checkout/cancel', CheckoutStarts::CANCEL_PATH, 'The server registers this path for every frontend with a key.');
        $this->assertSame(CheckoutStarts::RETURN_PATH, route('checkout.return', [], false));
        $this->assertSame(CheckoutStarts::CANCEL_PATH, route('checkout.cancel', [], false));
    }

    public function test_an_open_checkout_of_fields_says_plainly_where_they_do_not_load_or_scripts_are_off_and_offers_again_or_back(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script());

        $page = $this->get($this->path());

        $html = (string) $page->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<p class="[^"]*d-none" data-mh-checkout-loading>The payment fields are loading.</p>#', $html, 'The loading sentence shows only while script runs.');
        $this->assertMatchesRegularExpression('#<div class="alert alert-warning d-none" role="alert" data-mh-checkout-stuck[^>]*>\s*<p>The payment fields did not load. Nothing was charged. Try again, or go back.</p>\s*<a class="btn btn-primary" href="'.preg_quote($this->path(), '#').'"[^>]*>Try again</a>\s*<a class="btn mh-btn--soft" href="/portal/payments"[^>]*>Back to Billing</a>#', $html);
        $this->assertMatchesRegularExpression('#<noscript>\s*<div[^>]*data-testid="checkoutNoScript">\s*<p>The payment fields need JavaScript enabled in this browser. Nothing was charged. Enable JavaScript and try again, or go back.</p>\s*<a class="btn btn-primary" href="'.preg_quote($this->path(), '#').'">Try again</a>\s*<a class="btn mh-btn--soft" href="/portal/payments">Back to Billing</a>#', $html);
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary w-100 d-none" data-mh-checkout-pay#', $html, 'The button shows once the fields are drawn.');
        $this->assertStringNotContainsString('They are loading', $html);
    }

    public function test_an_open_checkout_at_the_companys_own_page_is_a_link_the_payer_presses_and_the_policy_stays_strict(): void
    {
        $this->keepCheckout(self::redirect(), 'aReturnStateOfSixteenOrMore');
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));

        $page = $this->get($this->path());

        $page->assertOk()->assertSee('href="https://pay.example.com/checkout/abc" rel="noreferrer"', false)->assertDontSee('data-mh-checkout-form', false);
        $page->assertHeader(ContentSecurityHeaders::HEADER, ContentSecurityHeaders::POLICY);
    }

    public function test_a_pending_checkout_is_read_until_the_reads_run_out_and_then_checks_again_by_itself(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('pending'));

        $page = $this->get($this->path());

        $page->assertOk()->assertSee('id="checkout" data-mh-part', false)->assertSee('data-mh-read-again="3"', false)->assertSee('data-mh-read-again-for="'.$this->checkoutId.'"', false)->assertDontSee('checkAgain.js', false)
            ->assertSee('Your payment is being processed. This page updates by itself in a moment. Do not pay again.')->assertDontSee('payment company');
        $this->assertCount(CheckoutWait::READS, $this->api->callsTo('GET', $this->api()));
        $this->assertCount(CheckoutWait::READS - 1, $this->pause->asked);
    }

    public function test_a_checkout_that_settles_on_the_second_read_says_it_is_paid_before_the_person_moves_on(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('pending'));
        $this->api->respond('GET', $this->api(), 200, $this->checkout('succeeded'));

        $page = $this->get($this->path());

        $page->assertOk()->assertSee('data-testid="checkoutSucceeded"', false)->assertSee('Paid. Thank you.')->assertSee('href="/portal/payments"', false);
        $this->assertCount(2, $this->api->callsTo('GET', $this->api()));
    }

    public function test_the_wait_s_own_read_with_nobody_signed_in_draws_the_checkout_as_it_now_stands(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('succeeded'));

        $read = $this->get($this->path(), [StartBrowserSession::READ_AGAIN_HEADER => 'checkout', 'Accept' => 'text/html']);

        $read->assertOk()->assertSee('id="checkout" data-mh-part', false)->assertSee('Paid. Thank you.');
    }

    public function test_a_checkout_that_only_saves_a_card_says_the_card_is_saved(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('succeeded', null, null, true, 0));

        $this->get($this->path())->assertOk()->assertSee('Your card is saved.')->assertDontSee('Amount');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function declines(): array
    {
        return [
            'for now' => ['tryAgainLater', 'The card was declined for now'],
            'for good' => ['neverWorks', 'will not work for this payment'],
            'the bank asks' => ['payerMustAct', 'Call the number on the back of the card'],
            'the company' => ['providerFault', 'could not process the payment just now'],
        ];
    }

    #[DataProvider('declines')]
    public function test_a_decline_says_why_in_plain_words_and_offers_another_try(string $reason, string $words): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('failed', $reason));

        $page = $this->get($this->path());

        $page->assertOk()->assertSee($words)->assertSee('action="/checkout/'.$this->checkoutId.'/retries"', false)->assertSee('Try again');
        $page->assertDontSee($reason);
    }

    public function test_while_a_check_is_asked_try_again_draws_it_disabled_until_it_answers_and_sends_its_answer(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('failed', 'tryAgainLater'));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r30bb3f0fd53ce15e518bc2f5ae563c8f"', 'state' => 'open', 'challenge' => ['etag' => '"ra5cdfae687d32fb6c96a0bbc8d9d2daa"', 'challengeId' => 'aChallengeId', 'parameters' => [
            'scriptUrl' => 'https://checks.example.net/api.js', 'widgetClass' => 'service-check', 'renderFunction' => 'checks.render', 'siteKey' => 'aSiteKey',
        ]], 'pausedAt' => null, 'pauseCause' => null]);
        $this->api->respond('POST', $this->api().'/retry', 409, A::refusal('paymentUnderWay', 'The payment for this is still going through. Wait for it to finish.'));

        $page = $this->get($this->path())->assertOk();
        $this->post($this->path().'/retries', ['challengeAnswer' => 'aChallengeId.aToken'])->assertRedirect($this->path());

        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-mh-challenge="aChallengeId"', $html);
        $this->assertMatchesRegularExpression('#disabled data-mh-challenge-send="aChallengeId"\s+data-testid="checkoutRetry"#', $html);
        $this->assertStringContainsString("frame-src 'self' https://checks.example.net", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertSame('aChallengeId.aToken', $this->api->callsTo('POST', $this->api().'/retry')[0]['body']['challengeAnswer'] ?? null);
    }

    public function test_while_a_check_is_asked_with_none_for_this_caller_try_again_is_drawn_as_ever_and_allows_no_host(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('failed', 'tryAgainLater'));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r30bb3f0fd53ce15e518bc2f5ae563c8f"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);

        $page = $this->get($this->path())->assertOk()->assertSee('Try again')->assertDontSee('data-mh-challenge', false)->assertDontSee(CheckoutWords::CHALLENGED);

        $this->assertDoesNotMatchRegularExpression('#disabled[^>]*data-testid="checkoutRetry"#', (string) $page->getContent());
        $this->assertStringNotContainsString('checks.example.net', (string) $page->headers->get('Content-Security-Policy'));
    }

    public function test_a_declined_checkout_that_only_saves_a_card_says_nothing_was_charged_once_and_nothing_was_saved(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('failed', 'payerMustAct', null, true, 0));

        $html = (string) $this->get($this->path())->assertOk()->getContent();

        $this->assertStringContainsString('Call the number on the back of the card, or use another card. Nothing was saved.', $html);
        $this->assertSame(1, substr_count(strtolower($html), 'nothing was charged'), 'The sentence says nothing was charged once.');
    }

    public function test_an_expired_checkout_that_only_saves_a_card_says_nothing_was_saved_and_not_that_a_payment_expired(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('expired', null, null, true, 0));

        $this->get($this->path())->assertOk()->assertSee('nothing was saved')->assertDontSee('This payment expired')->assertDontSee('nothing was charged');
    }

    public function test_a_dropped_checkout_says_nothing_was_charged_and_offers_the_way_back(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('dropped'));

        $this->get($this->path())->assertOk()->assertSee('nothing was charged')->assertDontSee('/retries', false);
    }

    public function test_a_checkout_this_session_did_not_start_is_not_found_and_nothing_is_called(): void
    {
        $this->keepCheckout(self::fields());
        $other = A::id('otherCheckout');

        $this->get('/checkout/'.$other)->assertNotFound();
        $this->post('/checkout/'.$other.'/completions', ['entry' => '{"testOutcome":"succeeded"}'])->assertRedirect('/');
        $this->assertSame(ShowCheckout::NOT_HERE, session('admin.refusal')['message'] ?? null, 'A press on a checkout this browser did not start is refused on the home page.');
        $this->post('/checkout/'.$other.'/retries')->assertRedirect('/');

        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/checkouts'))));
    }

    public function test_the_completion_passes_the_entry_on_unread_with_the_sessions_secret_and_keeps_none_of_it(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('POST', $this->api().'/complete', 202, $this->checkout('pending'));
        $key = str_repeat('ab', 16);

        $sent = $this->post($this->path().'/completions', ['entry' => '{"checkout":"sample-co-1","testOutcome":"succeeded","nested":{"a":"anEntryMarkerNeverKept"}}', 'idempotencyKey' => $key]);

        $sent->assertStatus(303)->assertRedirect($this->path());
        $call = $this->api->callsTo('POST', $this->api().'/complete')[0];
        $this->assertSame(['secret' => self::SECRET, 'entry' => ['checkout' => 'sample-co-1', 'testOutcome' => 'succeeded', 'nested' => ['a' => 'anEntryMarkerNeverKept']]], self::asSent($call['body']));
        $this->assertSame($key, $call['headers']['Idempotency-Key']);
        $this->assertStringContainsString(self::SECRET, (string) json_encode($this->app->make(Session::class)->all()), 'The session read is the one that keeps the checkout.');
        $this->assertStringNotContainsString('anEntryMarkerNeverKept', (string) json_encode($this->app->make(Session::class)->all()), 'The entry is kept nowhere.');
    }

    public function test_a_completion_whose_fields_gave_nothing_is_refused_without_a_call(): void
    {
        $this->keepCheckout(self::fields());

        $this->post($this->path().'/completions', ['entry' => '[1,2]'])->assertStatus(303)->assertRedirect($this->path());

        $this->assertSame([], $this->api->callsTo('POST', $this->api().'/complete'));
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script());
        $this->get($this->path())->assertSee('The payment fields sent nothing');
    }

    public function test_a_refused_completion_shows_the_servers_words_on_the_checkout_page(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('POST', $this->api().'/complete', 422, A::refusal('currencyRefused', 'This payment company does not take that currency.'));

        $this->post($this->path().'/completions', ['entry' => '{"testOutcome":"succeeded"}'])->assertRedirect($this->path());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script());

        $this->get($this->path())->assertSee('This payment company does not take that currency.');
    }

    public function test_a_completion_whose_answer_did_not_arrive_draws_the_form_again_with_the_key_it_was_sent_under(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('POST', $this->api().'/complete', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));
        $key = str_repeat('cd', 16);

        $this->post($this->path().'/completions', ['entry' => '{"testOutcome":"succeeded","marker":"anEntryNeverDrawnBack"}', 'idempotencyKey' => $key])->assertRedirect($this->path());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script());

        $page = $this->get($this->path());
        $page->assertSee('name="idempotencyKey" value="'.$key.'"', false)->assertDontSee('anEntryNeverDrawnBack');
    }

    public function test_a_completion_cut_off_after_it_was_sent_draws_the_form_again_with_the_key_it_was_sent_under(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->cutOff('POST', $this->api().'/complete');
        $key = str_repeat('cf', 16);

        $this->post($this->path().'/completions', ['entry' => '{"testOutcome":"succeeded","marker":"anEntryNeverDrawnBack"}', 'idempotencyKey' => $key])->assertRedirect($this->path());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script());

        $page = $this->get($this->path());
        $page->assertSee('name="idempotencyKey" value="'.$key.'"', false)->assertDontSee('anEntryNeverDrawnBack');
    }

    public function test_a_completion_refused_for_a_reason_that_changed_nothing_draws_the_form_again_with_a_new_key(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('POST', $this->api().'/complete', 422, A::refusal('currencyRefused', 'This payment company does not take that currency.'));
        $key = str_repeat('ce', 16);

        $this->post($this->path().'/completions', ['entry' => '{"testOutcome":"succeeded"}', 'idempotencyKey' => $key])->assertRedirect($this->path());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script());

        $page = $this->get($this->path());
        $page->assertSee('name="idempotencyKey" value="', false)->assertDontSee($key);
    }

    public function test_a_retry_whose_answer_did_not_arrive_draws_try_again_with_the_key_it_was_sent_under(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('POST', $this->api().'/retry', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));
        $key = str_repeat('cf', 16);

        $this->post($this->path().'/retries', ['idempotencyKey' => $key])->assertRedirect($this->path());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('failed', 'tryAgainLater'));

        $this->get($this->path())->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $this->assertSame($key, $this->api->callsTo('POST', $this->api().'/retry')[0]['headers']['Idempotency-Key']);
    }

    public function test_a_refused_retry_shows_the_servers_sentence_and_keeps_the_page_it_had(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('POST', $this->api().'/retry', 409, A::refusal('paymentUnderWay', 'The payment for this is still going through. Wait for it to finish.'));

        $this->post($this->path().'/retries')->assertRedirect($this->path());
        $this->api->respond('GET', $this->api(), 200, $this->checkout('failed', 'tryAgainLater'));

        $this->get($this->path())->assertSee('alert-title h4">The payment for this is still going through. Wait for it to finish.<', false);
    }

    public function test_a_retry_keeps_the_fresh_presentation_for_the_page(): void
    {
        $this->keepCheckout(self::fields());
        $this->api->respond('POST', $this->api().'/retry', 200, $this->checkout('open', null, self::fields(['new.pay.example.com'])));

        $this->post($this->path().'/retries')->assertStatus(303)->assertRedirect($this->path());

        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('POST', $this->api().'/retry')[0]['body']);
        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame(['new.pay.example.com'], $kept[$this->checkoutId]['presentation']['hosts']['script'] ?? null);
    }

    public function test_coming_back_from_the_companys_page_completes_the_checkout_its_state_names_with_the_query(): void
    {
        $this->keepCheckout(self::redirect(), 'aReturnStateOfSixteenOrMore');
        $this->api->respond('POST', $this->api().'/complete', 202, $this->checkout('pending'));

        $this->get('/checkout/return?state=aReturnStateOfSixteenOrMore&token=companyToken')->assertStatus(303)->assertRedirect($this->path());

        $this->assertSame(['secret' => self::SECRET, 'entry' => ['state' => 'aReturnStateOfSixteenOrMore', 'token' => 'companyToken']], self::asSent($this->api->callsTo('POST', $this->api().'/complete')[0]['body']));
    }

    public function test_a_state_this_session_did_not_start_is_not_found_on_either_way_back(): void
    {
        $this->keepCheckout(self::redirect(), 'aReturnStateOfSixteenOrMore');

        $this->get('/checkout/return?state=someoneElsesStateValue')->assertNotFound();
        $this->get('/checkout/cancel?state=someoneElsesStateValue')->assertNotFound();
        $this->get('/checkout/return')->assertNotFound();

        $this->assertSame([], $this->api->callsTo('POST', $this->api().'/complete'));
    }

    public function test_turning_back_on_the_companys_page_completes_nothing_and_says_nothing_was_charged(): void
    {
        $this->keepCheckout(self::redirect(), 'aReturnStateOfSixteenOrMore');
        $this->api->respond('GET', $this->api(), 200, $this->checkout('open'));

        $this->get('/checkout/cancel?state=aReturnStateOfSixteenOrMore')->assertRedirect($this->path());

        $this->get($this->path())->assertSee('You came back without paying');
        $this->assertSame([], $this->api->callsTo('POST', $this->api().'/complete'));
    }

    public function test_the_plugins_own_script_is_served_from_here_and_one_with_none_is_not_found(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$this->pluginId.'/checkoutScript', 200, self::script());
        $other = A::id('otherPlugin');
        $this->api->respond('GET', '/api/v1/paymentPlugins/'.$other.'/checkoutScript', 404, A::refusal('notFound', 'There is no such script.'));

        $served = $this->get('/checkout/plugins/'.$this->pluginId.'/script.js');

        $served->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
        $this->assertStringStartsWith('window.mhCheckoutPlugin', (string) $served->getContent());
        $this->get('/checkout/plugins/'.$other.'/script.js')->assertNotFound();
    }

    public function test_the_payments_page_keeps_the_strict_policy_whatever_its_request_carries(): void
    {
        $this->signInAsMember();
        $this->scriptPaymentsPage();

        $this->get('/portal/payments')->assertOk()->assertHeader(ContentSecurityHeaders::HEADER, ContentSecurityHeaders::POLICY);
    }

    /**
     * A call's body as it travels, in JSON, read back as arrays.
     *
     * @param  array<string, mixed>|string|null  $body  The body the client gave the transport.
     */
    private static function asSent(array|string|null $body): mixed
    {
        return json_decode((string) json_encode($body, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Script what the Billing page reads, all empty.
     */
    private function scriptPaymentsPage(): void
    {
        $person = '/api/v1/people/'.$this->personId;
        $this->api->respond('GET', $person.'/account', 200, IncludedPages::fold(['personId' => $this->personId, 'etag' => '"ra57676c6e346ff622cba143bf1f70089"', 'billingDay' => null, 'nextCharge' => null, 'owed' => ['amount' => 0, 'currency' => 'USD'], 'overdue' => ['amount' => 0, 'currency' => 'USD'], 'inCredit' => ['amount' => 0, 'currency' => 'USD'], 'savedMethod' => null, 'things' => [], 'legacySubscriptions' => []], ['things', 'legacySubscriptions']));
        $this->api->respond('GET', $person.'/invoices', 200, A::list([]));
        $this->api->respond('GET', $person.'/payments', 200, A::list([]));
        $this->api->respond('GET', $person.'/paymentMethods', 200, A::list([]));
    }
}
