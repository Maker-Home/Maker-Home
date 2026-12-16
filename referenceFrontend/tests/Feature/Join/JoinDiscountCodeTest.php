<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use App\Http\Controllers\Public\Join\ShowJoining;
use App\Http\Middleware\RespondToModal;
use App\Services\Purchases\DiscountCodeWords;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A discount code on the join page (docs/design.md PAY-17, R622), with the client faked: Apply sends the
 * code typed with the session's secret, and the page draws the lines, their discounts and the total as
 * the server answered them, the Pay button's amount with them; Remove takes it off; each refusal is drawn
 * beside the press in the server's words, the code typed kept in the field; the part is drawn only while
 * the purchase is open and no payment is under way; and a joining this browser did not start sends
 * nothing. Each press is sent with MH-Target, as the script sends it, and without.
 */
final class JoinDiscountCodeTest extends JoinTestCase
{
    /** A code the buyer types. */
    private const string CODE = 'SAMPLE-SPRING';

    /** What the server says of every code it refuses. */
    private const string REFUSED = 'This code cannot be used.';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/checkoutState', 200, ['etag' => '"reeb9460106e871f8918e7c9169f2a5eb"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function ways(): array
    {
        return ['as a page' => [false], 'in place' => [true]];
    }

    #[DataProvider('ways')]
    public function test_apply_sends_the_code_with_the_sessions_secret_and_the_page_draws_the_servers_discount_and_total(bool $inPlace): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)]));
        $before = (string) $this->get($this->purchasePath())->assertOk()->getContent();
        $this->assertInOrder($before, ['data-testid="joinPrice"', 'Total', '$50.00', 'action="'.$this->purchasePath().'/discount-code"', 'data-mh-target="'.ShowJoining::PRICE.'"',
            'name="_method" value="PUT"', 'name="idempotencyKey"', '>Discount code</label>', 'name="'.DiscountCodeWords::FIELD.'"', 'maxlength="40" autocomplete="off"', '>Apply</button>', 'Pay $50.00</button>']);
        $this->api->forgetResponses();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 200, $this->discounted());
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->discounted());

        $response = $this->call('PUT', $this->purchasePath().'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => ' '.self::CODE.' '], [], [], $inPlace ? InPlace::pressed(ShowJoining::PRICE, url($this->purchasePath())) : []);

        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'code' => self::CODE], $this->api->callsTo('PUT', $this->purchaseApi().'/discountCode')[0]['body'], 'The code typed, with the secret the session keeps.');
        $html = $this->drawn($response, $inPlace);
        $parts = InPlace::parts($html, ShowJoining::PRICE);
        $this->assertInOrder($parts['joinPrice'], ['Sample monthly plan, first month', '$50.00', 'data-testid="priceAdjustment"', 'Spring sample code', '-$10.00', 'Total', '$40.00',
            'name="_method" value="DELETE"', 'Discount code applied', '>Remove</button>']);
        $this->assertStringNotContainsString('data-testid="done"', $html, 'The price drawn again shows what the press did: nothing more is said.');
        $this->assertStringNotContainsString('name="'.DiscountCodeWords::FIELD.'"', $parts['joinPrice'], 'Applied, no field.');
        $this->assertStringContainsString('Pay $40.00</button>', $parts['joinPay'], 'The Pay button follows the server\'s total.');
        $this->assertStringNotContainsString(self::PURCHASE_SECRET, $html, 'The page never holds the secret.');
        $this->assertStringNotContainsString(self::CODE, $html, 'An applied code is never drawn back.');
    }

    #[DataProvider('ways')]
    public function test_remove_takes_the_code_off_and_the_page_draws_the_total_again(bool $inPlace): void
    {
        $this->keepPurchase();
        $this->api->respond('DELETE', $this->purchaseApi().'/discountCode', 200, $this->purchase('open', [self::asked(signed: true)]));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)]));

        $response = $this->call('DELETE', $this->purchasePath().'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16)], [], [], $inPlace ? InPlace::pressed(ShowJoining::PRICE, url($this->purchasePath())) : []);

        $this->assertSame(self::PURCHASE_SECRET, $this->api->callsTo('DELETE', $this->purchaseApi().'/discountCode')[0]['query']['secret'] ?? null);
        $html = $this->drawn($response, $inPlace);
        $parts = InPlace::parts($html, ShowJoining::PRICE);
        $this->assertInOrder($parts['joinPrice'], ['Total', '$50.00', '>Discount code</label>', '>Apply</button>']);
        $this->assertStringNotContainsString('data-testid="done"', $html, 'The price drawn again shows what the press did: nothing more is said.');
        $this->assertStringNotContainsString('priceAdjustment', $parts['joinPrice']);
        $this->assertStringContainsString('Pay $50.00</button>', $parts['joinPay']);
    }

    #[DataProvider('ways')]
    public function test_a_refused_code_is_drawn_beside_the_field_in_the_servers_words_with_what_was_typed(bool $inPlace): void
    {
        $this->keepPurchase();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 422, A::refusal('codeRefused', self::REFUSED));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)]));

        $response = $this->call('PUT', $this->purchasePath().'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => 'WRONG-GUESS'], [], [], $inPlace ? InPlace::pressed(ShowJoining::PRICE, url($this->purchasePath())) : []);

        $parts = InPlace::parts($this->drawn($response, $inPlace, true), ShowJoining::PRICE);
        $this->assertInOrder($parts['joinPrice'], ['name="'.DiscountCodeWords::FIELD.'"', 'value="WRONG-GUESS"', '>Apply</button>', 'data-testid="discountCodeRefused"', self::REFUSED]);
        $this->assertSame(1, substr_count($parts['joinPrice'], 'data-testid="refusal"'), 'The server\'s words, once, and nothing more.');
        $this->assertStringContainsString('Pay $50.00</button>', $parts['joinPay']);
        $this->assertSame(1, count($this->api->callsTo('PUT', $this->purchaseApi().'/discountCode')), 'The page sends the code once and never again by itself.');
    }

    public function test_a_guess_past_the_servers_limit_is_drawn_in_the_servers_words(): void
    {
        $this->keepPurchase();
        $this->api->respondWithHeaders('PUT', $this->purchaseApi().'/discountCode', 429, A::refusal('overLimit', 'Too many tries. Wait a minute, then try again.'), ['Retry-After' => '60']);
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open'));

        $this->put($this->purchasePath().'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => 'GUESS'])->assertRedirect($this->purchasePath());

        $this->assertInOrder($this->price(), ['value="GUESS"', 'data-testid="discountCodeRefused"', 'Too many tries. Wait a minute, then try again.']);
    }

    public function test_an_expired_purchase_is_drawn_with_the_way_to_start_again(): void
    {
        $this->keepPurchase();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 409, A::refusal('purchaseExpired', 'The time to finish this has run out.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open'));

        $this->put($this->purchasePath().'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertRedirect($this->purchasePath());

        $this->assertInOrder($this->price(), ['data-testid="discountCodeRefused"', 'The time to finish this has run out.', 'href="/join/plans/'.$this->planId.'"', 'Start again']);
    }

    public function test_a_payment_under_way_is_drawn_and_the_code_is_not_offered_while_it_is(): void
    {
        $this->keepPurchase();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 409, A::refusal('paymentUnderWay', 'The payment for this is still going through. Wait for it to finish.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [], 5000, ['paymentUnderWay' => true]));

        $this->put($this->purchasePath().'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertRedirect($this->purchasePath());

        $price = $this->price();
        $this->assertStringContainsString('The payment for this is still going through. Wait for it to finish.', $price);
        $this->assertStringNotContainsString('data-testid="discountCodeApply"', $price, 'No code is offered while a payment is under way.');
        $this->assertStringNotContainsString('data-testid="discountCodeRemove"', $price);
    }

    public function test_a_price_that_cannot_be_worked_out_is_drawn_in_the_servers_words(): void
    {
        $this->keepPurchase();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 503, A::refusal('priceUnavailable', 'The price cannot be worked out just now.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open'));

        $this->put($this->purchasePath().'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertRedirect($this->purchasePath());

        $this->assertInOrder($this->price(), ['value="'.self::CODE.'"', 'data-testid="discountCodeRefused"', 'The price cannot be worked out just now.']);
    }

    public function test_an_answer_whose_outcome_is_unknown_says_it_may_have_gone_through_and_never_to_try_again(): void
    {
        $this->keepPurchase();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 503, A::refusal('unavailable', 'This cannot be done just now. Try again later.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->discounted());

        $this->put($this->purchasePath().'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertRedirect($this->purchasePath());

        $price = $this->price();
        $this->assertInOrder($price, ['$40.00', 'Discount code applied', DiscountCodeWords::MAY_HAVE_GONE_THROUGH]);
        $this->assertStringNotContainsString('Try again', $price);
    }

    public function test_a_completed_joining_draws_no_code(): void
    {
        $this->keepPurchase(email: 'visitor@example.org');
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('completed'));

        $this->get($this->purchasePath())->assertOk()->assertSee('Welcome. Your membership has started')->assertDontSee('data-testid="discountCode"', false);
    }

    public function test_a_joining_this_browser_did_not_start_is_not_found_and_sends_nothing(): void
    {
        $this->put($this->purchasePath().'/discount-code', ['idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertNotFound()->assertSee('This joining cannot be found here');
        $this->delete($this->purchasePath().'/discount-code', ['idempotencyKey' => str_repeat('ab', 16)])->assertNotFound();

        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/purchases'))));
    }

    /**
     * What the press answered, then the page the browser reads next: with MH-Target, the answer that names
     * the page and the page read for its parts; without, the redirect and the page.
     *
     * @param  TestResponse<Response>  $response  The press's answer.
     * @param  bool  $inPlace  Whether the press was sent as the script sends it.
     * @param  bool  $refused  Whether the press was refused, which comes back to the page either way.
     */
    private function drawn(TestResponse $response, bool $inPlace, bool $refused = false): string
    {
        if ($inPlace) {
            $refused ? $response->assertStatus(303)->assertRedirect($this->purchasePath()) : $response->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $this->purchasePath());

            return (string) $this->get($this->purchasePath(), InPlace::read(ShowJoining::PRICE))->assertOk()->getContent();
        }
        $response->assertStatus(303)->assertRedirect($this->purchasePath());

        return (string) $this->get($this->purchasePath())->assertOk()->getContent();
    }

    /**
     * The card "What you pay", as the page draws it now.
     */
    private function price(): string
    {
        return InPlace::part((string) $this->get($this->purchasePath())->assertOk()->getContent(), 'joinPrice');
    }

    /**
     * The purchase as the server prices it with the sample code: $50 less $10, $40 in all.
     *
     * @return array<string, mixed>
     */
    private function discounted(): array
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $purchase = $this->purchase('open', [self::asked(signed: true)], 4000, ['discountCodeApplied' => true]);
        $purchase['price']['lines'][0] = [...$purchase['price']['lines'][0], 'listPrice' => $money(5000), 'adjustments' => [['amount' => $money(-1000), 'reason' => 'Spring sample code']]];

        return $purchase;
    }
}
