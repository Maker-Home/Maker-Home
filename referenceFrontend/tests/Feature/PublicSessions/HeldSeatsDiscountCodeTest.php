<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\NonmemberSide;
use App\Http\Middleware\RespondToModal;
use App\Services\Purchases\DiscountCodeWords;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\Support\InPlace;

/**
 * A discount code on a session's held seats (docs/design.md PAY-17, R622), for a visitor, with the client
 * faked: Apply sends the code typed with the secret this browser keeps, and the side draws the discount
 * and the total as the server answered them, its Pay button's amount with them; Remove takes it off; each
 * refusal is drawn beside the press in the server's words, the code typed kept in the field; an expired
 * purchase draws the form again, the way to start again; the part is drawn only while the seats are held
 * and no payment is under way; and a purchase this browser does not hold sends nothing. Each press is sent
 * with MH-Target, as the script sends it, and without.
 */
final class HeldSeatsDiscountCodeTest extends PortalTestCase
{
    /** The purchase's secret, as the server shows it once. */
    private const string SECRET = 'aPurchaseSecretOfAtLeastOneHundredTwentyEightBitsXyz';

    /** A code the buyer types. */
    private const string CODE = 'SAMPLE-SPRING';

    /** The session's id. */
    private string $sessionId;

    /** The purchase's id. */
    private string $purchaseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionId = A::id('event');
        $this->purchaseId = A::id('purchase');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->fallback('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts, ['dateOfBirthAsked' => false]));
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function ways(): array
    {
        return ['as a page' => [false], 'in place' => [true]];
    }

    #[DataProvider('ways')]
    public function test_apply_sends_the_code_with_the_kept_secret_and_the_side_draws_the_servers_discount_and_total(bool $inPlace): void
    {
        $this->hold();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase());
        $before = InPlace::part($this->page(), NonmemberSide::PART);
        $this->assertInOrder($before, [NonmemberSide::HELD_TITLE, '$35.00', 'action="'.$this->path().'/purchases/'.$this->purchaseId.'/discount-code"', 'data-mh-target="'.NonmemberSide::PART.'"',
            'name="_method" value="PUT"', 'name="idempotencyKey"', '>Discount code</label>', 'name="'.DiscountCodeWords::FIELD.'"', '>Apply</button>', '>Pay $35.00</button>']);
        $this->api->forgetResponses();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 200, $this->discounted());
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->discounted());

        $response = $this->call('PUT', $this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE], [], [], $this->pressed($inPlace));

        $this->assertSame(['secret' => self::SECRET, 'code' => self::CODE], $this->api->callsTo('PUT', $this->purchaseApi().'/discountCode')[0]['body'], 'The code typed, with the secret this browser keeps.');
        $html = $this->drawn($response, $inPlace);
        $side = InPlace::part($html, NonmemberSide::PART);
        $this->assertInOrder($side, [NonmemberSide::HELD_TITLE, '$25.00', 'A seat', '$35.00', 'data-testid="priceAdjustment"', 'Spring sample code', '-$10.00',
            'name="_method" value="DELETE"', 'Discount code applied', '>Remove</button>', '>Pay $25.00</button>']);
        $this->assertStringNotContainsString('data-testid="done"', $html, 'The price drawn again shows what the press did: nothing more is said.');
        $this->assertStringNotContainsString('data-testid="eventNonmemberDone"', $side, 'What the press did is said once, as the notice.');
        $this->assertStringNotContainsString(self::SECRET, $html, 'The page never holds the secret.');
        $this->assertStringNotContainsString(self::CODE, $html, 'An applied code is never drawn back.');
    }

    #[DataProvider('ways')]
    public function test_remove_takes_the_code_off_and_the_side_draws_the_total_again(bool $inPlace): void
    {
        $this->hold();
        $this->api->respond('DELETE', $this->purchaseApi().'/discountCode', 200, $this->purchase());
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase());

        $response = $this->call('DELETE', $this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16)], [], [], $this->pressed($inPlace));

        $this->assertSame(self::SECRET, $this->api->callsTo('DELETE', $this->purchaseApi().'/discountCode')[0]['query']['secret'] ?? null);
        $html = $this->drawn($response, $inPlace);
        $side = InPlace::part($html, NonmemberSide::PART);
        $this->assertInOrder($side, ['$35.00', '>Discount code</label>', '>Apply</button>', '>Pay $35.00</button>']);
        $this->assertStringNotContainsString('data-testid="done"', $html, 'The price drawn again shows what the press did: nothing more is said.');
        $this->assertStringNotContainsString('priceAdjustment', $side);
        $this->assertStringNotContainsString(self::SECRET, $html);
    }

    #[DataProvider('ways')]
    public function test_a_refused_code_is_drawn_beside_the_field_in_the_servers_words_with_what_was_typed(bool $inPlace): void
    {
        $this->hold();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 422, A::refusal('codeRefused', 'This code cannot be used.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase());

        $response = $this->call('PUT', $this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => 'WRONG-GUESS'], [], [], $this->pressed($inPlace));

        $side = InPlace::part($this->drawn($response, $inPlace, true), NonmemberSide::PART);
        $this->assertInOrder($side, ['name="'.DiscountCodeWords::FIELD.'"', 'value="WRONG-GUESS"', '>Apply</button>', 'data-testid="discountCodeRefused"', 'This code cannot be used.', '>Pay $35.00</button>']);
        $this->assertStringNotContainsString('data-testid="eventNonmemberRefused"', $side, 'The refusal is beside its press, not at the top of the side.');
        $this->assertCount(1, $this->api->callsTo('PUT', $this->purchaseApi().'/discountCode'), 'The page sends the code once and never again by itself.');
    }

    public function test_a_guess_past_the_servers_limit_is_drawn_in_the_servers_words(): void
    {
        $this->hold();
        $this->api->respondWithHeaders('PUT', $this->purchaseApi().'/discountCode', 429, A::refusal('overLimit', 'Too many tries. Wait a minute, then try again.'), ['Retry-After' => '60']);
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase());

        $this->put($this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => 'GUESS'])->assertRedirect($this->path());

        $this->assertInOrder($this->side(), ['value="GUESS"', 'data-testid="discountCodeRefused"', 'Too many tries. Wait a minute, then try again.']);
    }

    public function test_an_expired_purchase_draws_the_form_again_with_the_servers_words(): void
    {
        $this->hold();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 409, A::refusal('purchaseExpired', 'The time to finish this has run out.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase(['state' => 'expired']));

        $this->put($this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertRedirect($this->path());

        $side = $this->side();
        $this->assertInOrder($side, [NonmemberSide::RAN_OUT, 'data-testid="eventNonmemberRefused"', 'The time to finish this has run out.', 'data-testid="eventPurchaseForm"', NonmemberSide::CONTINUE_PAID]);
        $this->assertStringNotContainsString('data-testid="discountCode"', $side);
    }

    public function test_a_payment_under_way_is_drawn_and_the_code_is_not_offered_while_it_is(): void
    {
        $this->hold();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 409, A::refusal('paymentUnderWay', 'The payment for this is still going through. Wait for it to finish.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase(['paymentUnderWay' => true]));

        $this->put($this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertRedirect($this->path());

        $side = $this->side();
        $this->assertInOrder($side, ['data-testid="eventNonmemberRefused"', 'The payment for this is still going through. Wait for it to finish.']);
        $this->assertStringNotContainsString('data-testid="discountCode"', $side, 'No code is offered while a payment is under way.');
    }

    public function test_a_price_that_cannot_be_worked_out_is_drawn_in_the_servers_words(): void
    {
        $this->hold();
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 503, A::refusal('priceUnavailable', 'The price cannot be worked out just now.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase());

        $this->put($this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertRedirect($this->path());

        $this->assertInOrder($this->side(), ['value="'.self::CODE.'"', 'data-testid="discountCodeRefused"', 'The price cannot be worked out just now.']);
    }

    public function test_an_answer_whose_outcome_is_unknown_says_it_may_have_gone_through_and_never_to_try_again(): void
    {
        $this->hold();
        $this->api->respond('DELETE', $this->purchaseApi().'/discountCode', 503, A::refusal('unavailable', 'This cannot be done just now. Try again later.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase());

        $this->delete($this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16)])->assertRedirect($this->path());

        $side = $this->side();
        $this->assertInOrder($side, ['>Apply</button>', DiscountCodeWords::MAY_HAVE_GONE_THROUGH]);
        $this->assertStringNotContainsString('Try again', $side);
    }

    public function test_a_completed_purchase_draws_no_code(): void
    {
        $this->hold();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase(['state' => 'completed', 'discountCodeApplied' => true]));

        $side = $this->side();
        $this->assertStringContainsString(NonmemberSide::DONE_TITLE, $side);
        $this->assertStringNotContainsString('data-testid="discountCode"', $side);
    }

    public function test_a_purchase_this_browser_does_not_hold_sends_nothing(): void
    {
        $this->put($this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertStatus(303)->assertRedirect($this->path());
        $this->delete($this->path().'/purchases/'.$this->purchaseId.'/discount-code', ['idempotencyKey' => str_repeat('ab', 16)])->assertStatus(303)->assertRedirect($this->path());
        $this->hold();
        $other = A::id('another');
        $this->put($this->path().'/purchases/'.$other.'/discount-code', ['idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE])->assertRedirect($this->path());

        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/purchases'))));
    }

    /**
     * Hold the purchase for the session in this browser's session, as the press that holds the seats keeps it.
     */
    private function hold(): void
    {
        $this->withSession([HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $this->purchaseId, 'secret' => self::SECRET, 'children' => 0]]]);
    }

    /**
     * The headers of the press: as the script sends it, from the session's page, or as a plain form.
     *
     * @param  bool  $inPlace  Whether it is sent as the script sends it.
     * @return array<string, string>
     */
    private function pressed(bool $inPlace): array
    {
        return $inPlace ? InPlace::pressed(NonmemberSide::PART, url($this->path())) : [];
    }

    /**
     * What the press answered, then the page the browser reads next: with MH-Target, the answer that names
     * the page and the page read for the side; without, the redirect and the page.
     *
     * @param  TestResponse<Response>  $response  The press's answer.
     * @param  bool  $inPlace  Whether the press was sent as the script sends it.
     * @param  bool  $refused  Whether the press was refused, which comes back to the page either way.
     */
    private function drawn(TestResponse $response, bool $inPlace, bool $refused = false): string
    {
        if ($inPlace && ! $refused) {
            $response->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url($this->path()));

            return (string) $this->get($this->sessionPage($this->path()), InPlace::read(NonmemberSide::PART))->assertOk()->getContent();
        }
        $response->assertStatus(303)->assertRedirect($this->path());

        return $inPlace ? (string) $this->get($this->sessionPage($this->path()), InPlace::read(NonmemberSide::PART))->assertOk()->getContent() : $this->page();
    }

    /**
     * The session's page, as a visitor opens it.
     */
    private function page(): string
    {
        return (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();
    }

    /**
     * The nonmember's side, as the session's page draws it now.
     */
    private function side(): string
    {
        return InPlace::part($this->page(), NonmemberSide::PART);
    }

    /**
     * The session's page's path.
     */
    private function path(): string
    {
        return '/sessions/'.$this->sessionId;
    }

    /**
     * The purchase, as the API's path names it.
     */
    private function purchaseApi(): string
    {
        return '/api/v1/purchases/'.$this->purchaseId;
    }

    /**
     * The purchase as the server answers it: open, one seat held for ten minutes at $35.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function purchase(array $fields = []): array
    {
        $money = C::money(3500);

        return CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"r38d35d659da32bb4978e63758cba4437"', 'type' => 'registration', 'state' => 'open',
            'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
            'subject' => ['type' => 'event', 'id' => $this->sessionId, 'etag' => '"r1cdc15bfd169b1b177224610c9847d5d"', 'name' => 'Sample class'],
            'quantity' => 1,
            'price' => ['lines' => [['type' => 'classSeat', 'forId' => $this->sessionId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]],
                'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments',
            'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null,
            ...$fields,
        ]);
    }

    /**
     * The purchase as the server prices it with the sample code: $35 less $10, $25 in all.
     *
     * @return array<string, mixed>
     */
    private function discounted(): array
    {
        $purchase = $this->purchase(['discountCodeApplied' => true]);
        $purchase['price']['lines'][0] = [...$purchase['price']['lines'][0], 'adjustments' => [['amount' => C::money(-1000), 'reason' => 'Spring sample code']],
            'beforeTax' => C::money(2500), 'total' => C::money(2500)];
        $purchase['price'] = [...$purchase['price'], 'beforeTax' => C::money(2500), 'total' => C::money(2500)];

        return $purchase;
    }

    /**
     * Assert that the parts are in the page in this order.
     *
     * @param  string  $html  The page or a part of it.
     * @param  list<string>  $parts  The parts, in order.
     */
    private function assertInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'In order: '.$part);
            $at = $found + strlen($part);
        }
    }
}
