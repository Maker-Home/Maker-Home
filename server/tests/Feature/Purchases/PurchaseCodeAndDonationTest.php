<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Donations\DonationOffers;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\ClaimingOrderType;
use App\Enums\Purchases\PurchaseState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Ledger\LedgerReader;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Services\Purchases\Purchases;
use App\Support\Memberships\Money;
use App\Support\Purchases\StartedPurchase;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Seams\RefusingDonationOffers;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\PricingFixture;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\RateLimits\GuessesCountedOnce;
use Tests\Support\Seams\FakeDonationOffers;

/**
 * A discount code and a donation on a purchase (docs/design.md PAY-17, PAY-18, R622): the four setters
 * against what they declare, the price worked out again by the one quote, the code's use claimed when the
 * purchase's charge is ordered or it is completed with nothing to pay, a claim freed by the purchase's own
 * end, and the donation line carried onto the invoice beside the type's own lines. A refused code and a
 * wrong secret are each written as a refused credential and counted once, as a failure of the class.
 */
final class PurchaseCodeAndDonationTest extends PurchasesTestCase
{
    use GuardedWrites;
    use GuessesCountedOnce;

    private PricingFixture $pricing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->app->instance(DonationOffers::class, new FakeDonationOffers(self::CURRENCY));
        // The totals here are untaxed, and the table of which class each type of line is in is shared by
        // the run, so every type is put in no class, whatever an earlier test put it in.
        $table = $this->app->make(TaxTable::class);
        foreach (InvoiceLineType::cases() as $type) {
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
        }
    }

    public function test_a_code_set_prices_every_line_again_and_cleared_prices_them_without_it(): void
    {
        $started = $this->purchases->made([2000, 1000]);
        $code = $this->pricing->shareCode();

        $this->setCode($started, strtolower($code->code))->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('discountCodeApplied', true)->assertJsonPath('price.total.amount', 2250)
            ->assertJsonPath('price.lines.0.adjustments.0.amount.amount', -500)->assertJsonPath('price.lines.0.adjustments.0.reason', 'A sample discount')
            ->assertJsonPath('price.lines.1.beforeTax.amount', 750);
        $this->assertSame(2250, $this->stand($started)->total_amount);
        $this->assertSame($code->id, $this->stand($started)->discount_code_id);
        $this->assertSame(0, $this->claimsOf($code), 'Setting a code claims nothing.');

        $this->setCode($started, $code->code)->assertStatus(200)->assertJsonPath('price.total.amount', 2250);
        $this->clearCode($started)->assertStatus(200)->assertJsonPath('discountCodeApplied', false)->assertJsonPath('price.total.amount', 3000)
            ->assertJsonPath('price.lines.0.adjustments', []);
        $this->clearCode($started)->assertStatus(200)->assertJsonPath('price.total.amount', 3000);
        $this->assertNull($this->stand($started)->discount_code_id);
    }

    public function test_the_setters_take_the_secret_alone_and_refuse_an_undeclared_field(): void
    {
        $started = $this->purchases->made([900]);
        $id = $started->view->purchase->public_id;
        $wrong = 'not-the-secret-'.$this->unknownId()->value;
        $code = $this->pricing->shareCode();

        $this->callOperationFromRead('PUT', "/api/v1/purchases/{$id}/discountCode", ['secret' => $wrong, 'code' => $code->code])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$this->unknownId()->value.'/discountCode', ['secret' => $wrong, 'code' => $code->code])->assertStatus(404);
        $this->callOperationFromRead('DELETE', "/api/v1/purchases/{$id}/discountCode?secret={$wrong}")->assertStatus(404);
        $this->callOperationFromRead('PUT', "/api/v1/purchases/{$id}/donation", ['secret' => $wrong, 'itemPriceId' => FakeDonationOffers::PRICE_ID, 'amount' => ['amount' => 500, 'currency' => self::CURRENCY]])->assertStatus(404);
        $this->callOperationFromRead('DELETE', "/api/v1/purchases/{$id}/donation?secret={$wrong}")->assertStatus(404);
        $this->callOperationFromRead('PUT', "/api/v1/purchases/{$id}/discountCode", ['secret' => $started->secret, 'code' => $code->code, 'extra' => true])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PUT', "/api/v1/purchases/{$id}/discountCode", ['secret' => $started->secret, 'code' => ''])->assertStatus(400);
        $this->callOperationFromRead('PUT', "/api/v1/purchases/{$id}/donation", ['secret' => $started->secret, 'itemPriceId' => FakeDonationOffers::PRICE_ID, 'amount' => ['amount' => 0, 'currency' => self::CURRENCY]])->assertStatus(400);

        $this->assertNull($this->stand($started)->discount_code_id, 'A refused call changed nothing.');
        $this->assertSame(900, $this->stand($started)->total_amount);
    }

    public function test_a_refused_code_is_one_answer_written_once_and_counted_once_as_a_failure(): void
    {
        $started = $this->purchases->made([1500]);
        $ended = $this->pricing->endedCode($this->fixture->day(-20), $this->fixture->day(-10));

        $unknown = $this->setCode($started, 'NO-SUCH-CODE')->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $over = $this->setCode($started, $ended->code)->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $this->assertSame($unknown->getContent(), $over->getContent(), 'A stranger learns nothing of which.');

        $right = $this->pricing->shareCode()->code;
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);
        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->setCode($started, 'ANOTHER-GUESS'),
            [422, 'codeRefused'],
            fn (): TestResponse => $this->setCode($started, $right),
            200,
            'ANOTHER-GUESS',
            fn (): int => $this->stand($started)->discount_code_id === null ? 0 : 1,
        );
    }

    public function test_a_refused_code_is_written_as_a_guess_by_the_one_rule_every_operation_that_takes_a_code_follows(): void
    {
        $started = $this->purchases->made([1500]);
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);

        $this->assertCodesRecordedByTheOneRule(
            $address,
            fn (string $code): TestResponse => $this->setCode($started, $code),
            ['NO-SUCH-CODE', $this->pricing->endedCode($this->fixture->day(-20), $this->fixture->day(-10))->code, $this->pricing->shareCode(forPersonId: $this->app->make(PersonFixture::class)->person()->public_id)->code],
            $this->pricing->shareCode(type: InvoiceLineType::PlanChangeCharge)->code,
        );
    }

    public function test_a_wrong_secret_of_a_purchase_is_written_once_and_counted_once_as_a_failure(): void
    {
        $started = $this->purchases->made([1500]);
        $code = $this->pricing->shareCode()->code;
        $wrong = str_repeat('w', strlen($started->secret));
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->callOperation('PUT', '/api/v1/purchases/'.$started->view->purchase->public_id.'/discountCode', ['secret' => $wrong, 'code' => $code]),
            [404, 'notFound'],
            fn (): TestResponse => $this->setCode($started, $code),
            200,
            $wrong,
            fn (): int => $this->stand($started)->discount_code_id === null ? 0 : 1,
        );
    }

    public function test_a_code_for_one_person_is_refused_to_a_buyer_not_on_record_and_given_to_that_person(): void
    {
        $person = $this->people->person();
        $named = $this->pricing->shareCode(forPersonId: $person->public_id);
        $visitor = $this->purchases->made([1200]);
        $theirs = $this->purchases->made([1200], buyer: $person);

        $this->setCode($visitor, $named->code)->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $this->setCode($theirs, $named->code)->assertStatus(200)->assertJsonPath('price.total.amount', 900);
    }

    public function test_a_code_that_takes_nothing_off_any_line_is_refused(): void
    {
        $started = $this->purchases->made([1200]);
        $forSeats = $this->pricing->shareCode(type: InvoiceLineType::ClassSeat);

        $this->setCode($started, $forSeats->code)->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
    }

    public function test_paying_claims_the_use_with_no_payer_and_placing_gives_it_the_buyer(): void
    {
        $started = $this->purchases->made([2000]);
        $code = $this->pricing->amountCode(new Money(500, self::CURRENCY));
        $preview = $this->setCode($started, $code->code)->assertStatus(200)->json('price.total.amount');

        $begun = $this->startCheckout($started)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 1500);
        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);
        $claim = $this->stored(DiscountRedemption::class)->where('discount_code_id', $code->id)->sole();
        $this->assertInstanceOf(DiscountRedemption::class, $claim);
        $this->assertNull($claim->person_id, 'The buyer is not on record while the charge is under way.');
        $this->assertSame([ClaimingOrderType::Purchase, $started->view->purchase->public_id], [$claim->order_type, $claim->order_reference]);

        $this->work();

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $claim->refresh();
        $this->assertSame($purchase->buyer_person_id, $claim->person_id, 'Placing gives the claim its payer.');
        $invoice = $this->stored(Invoice::class)->whereKey($purchase->invoice_id)->sole();
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertSame($preview, $this->app->make(LedgerReader::class)->view($invoice)->total(), 'The invoice charges what the buyer was shown.');
        $this->assertSame(1, $this->app->make(DiscountRedemptions::class)->uses([$code])[$code->id]);
    }

    public function test_a_purchase_that_expires_frees_its_use_with_no_sweep(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $first = $this->purchases->made([1000]);
        $this->setCode($first, $code->code)->assertStatus(200);
        $this->startCheckout($first)->assertStatus(201);
        $this->assertSame(1, $this->app->make(DiscountRedemptions::class)->uses([$code])[$code->id], 'The checkout begun holds the use while it can be paid.');

        $second = $this->purchases->made([1000]);
        $this->setCode($second, $code->code)->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
        $this->setCode($first, $code->code)->assertStatus(200)->assertJsonPath('price.total.amount', 750);

        $this->travel(PurchaseFixture::SECONDS + 1)->seconds();
        $this->assertSame(PurchaseState::Expired, $this->app->make(Purchases::class)->stateOf($this->stand($first)));
        $this->assertSame(0, $this->app->make(DiscountRedemptions::class)->uses([$code])[$code->id], 'The expired purchase holds no use.');
        $third = $this->purchases->made([1000]);
        $this->setCode($third, $code->code)->assertStatus(200);
    }

    public function test_a_code_changed_after_a_failed_charge_releases_the_first_claim_when_the_next_charge_is_ordered(): void
    {
        $first = $this->pricing->shareCode();
        $second = $this->pricing->shareCode(shareOffMillionths: 500000);
        $started = $this->purchases->made([1000]);
        $this->setCode($started, $first->code)->assertStatus(200);
        $this->pay($started, 'declined');
        $this->setCode($started, $second->code)->assertStatus(200)->assertJsonPath('price.total.amount', 500);

        $begun = $this->startCheckout($started)->assertStatus(201);
        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);

        $this->assertNotNull($this->stored(DiscountRedemption::class)->where('discount_code_id', $first->id)->sole()->released_at);
        $this->assertSame(1, $this->claimsOf($second));
    }

    public function test_a_purchase_with_nothing_to_pay_claims_its_code_when_it_is_completed(): void
    {
        $code = $this->pricing->shareCode(shareOffMillionths: 1000000, usesAllowed: 1);
        $started = $this->purchases->made([1000]);
        $this->setCode($started, $code->code)->assertStatus(200)->assertJsonPath('price.total.amount', 0);
        $other = $this->purchases->made([1000]);
        $this->setCode($other, $code->code)->assertStatus(200);

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/complete', ['secret' => $started->secret])->assertStatus(200)->assertJsonPath('state', 'completed');
        $claim = $this->stored(DiscountRedemption::class)->where('discount_code_id', $code->id)->sole();
        $this->assertSame($this->stand($started)->buyer_person_id, $claim->person_id);

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$other->view->purchase->public_id.'/complete', ['secret' => $other->secret])->assertStatus(409)->assertJsonPath('error.code', 'paymentNeeded');
        $this->assertNull($this->stand($other)->completed_at);
        $this->read($other)->assertJsonPath('discountCodeApplied', false)->assertJsonPath('price.total.amount', 1000);
    }

    public function test_a_donation_is_one_more_line_no_code_takes_anything_off_and_the_invoice_carries_it(): void
    {
        $started = $this->purchases->made([2000]);
        $code = $this->pricing->shareCode();
        $this->setCode($started, $code->code)->assertStatus(200);

        $this->setDonation($started, 1000)->assertStatus(200)->assertJsonPath('price.total.amount', 2500)
            ->assertJsonPath('price.lines.1.type', 'donation')->assertJsonPath('price.lines.1.adjustments', [])->assertJsonPath('price.lines.1.total.amount', 1000);
        $this->setDonation($started, 700)->assertStatus(200)->assertJsonPath('price.total.amount', 2200)->assertJsonCount(2, 'price.lines');
        $this->clearDonation($started)->assertStatus(200)->assertJsonPath('price.total.amount', 1500)->assertJsonCount(1, 'price.lines');
        $this->clearDonation($started)->assertStatus(200)->assertJsonCount(1, 'price.lines');
        $this->setDonation($started, 300)->assertStatus(200)->assertJsonPath('price.total.amount', 1800);
        $this->clearCode($started)->assertStatus(200)->assertJsonPath('price.total.amount', 2300)->assertJsonPath('price.lines.1.type', 'donation');

        $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $purchase->invoice_id)->orderBy('id')->get();
        $this->assertSame([InvoiceLineType::Fee, InvoiceLineType::Donation], array_map(static fn (InvoiceLine $line): InvoiceLineType => $line->type, array_values($lines->all())));
        $this->assertSame(1, $this->type->places, 'The type placed its own line alone.');
    }

    public function test_a_donation_in_another_currency_is_refused(): void
    {
        $started = $this->purchases->made([2000]);

        $this->setDonation($started, 500, 'EUR')->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');
        $this->assertSame(2000, $this->stand($started)->total_amount);
    }

    public function test_a_donation_is_refused_where_donations_are_not_taken(): void
    {
        $this->app->instance(DonationOffers::class, new RefusingDonationOffers);
        $started = $this->purchases->made([2000]);

        $this->setDonation($started, 500)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertSame(2000, $this->stand($started)->total_amount);
    }

    public function test_the_setters_are_refused_once_the_purchase_is_no_longer_open(): void
    {
        $started = $this->purchases->made([1000]);
        $code = $this->pricing->shareCode();
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancel', ['secret' => $started->secret])->assertStatus(200);

        $this->setCode($started, $code->code)->assertStatus(409)->assertJsonPath('error.code', 'purchaseExpired');
        $this->clearCode($started)->assertStatus(409)->assertJsonPath('error.code', 'purchaseExpired');
        $this->setDonation($started, 500)->assertStatus(409)->assertJsonPath('error.code', 'purchaseExpired');
        $this->clearDonation($started)->assertStatus(409)->assertJsonPath('error.code', 'purchaseExpired');
    }

    public function test_each_write_of_a_purchase_is_refused_without_its_tag_and_from_one_a_discount_changed_since_moved_past(): void
    {
        $this->assertRefusedWithoutTag($this->purchaseWrites(), []);
        $this->assertStaleRefusedAndCurrentTaken($this->purchaseWrites(), []);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_and_a_token_and_a_key_with_the_secret_are_held_to_the_tag_as_anyone_is(): void
    {
        $people = $this->app->make(PersonFixture::class);
        [, $token] = $this->signedInWithPersonalToken([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], KeyActorChecks::withFactor($this->app, $people));
        $key = KeysAlone::headers(KeysAlone::make($this->app, $people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]));

        $this->assertWeakAndAnyRefused($this->purchaseWrites()['setPurchaseDonation'], []);
        $this->assertGuardedFor($this->purchaseWrites()['cancelPurchase'], $token, 'A personal token');
        $this->assertGuardedFor($this->purchaseWrites()['setPurchaseDonation'], $key, 'An integration key');
    }

    public function test_a_caller_without_the_secret_drew_no_version_and_is_answered_as_for_a_purchase_that_does_not_exist(): void
    {
        $started = $this->purchases->made([1500]);
        $path = '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancel';

        $wrong = $this->callOperation('POST', $path, ['secret' => str_repeat('w', strlen($started->secret))]);
        $this->assertSame([404, 'notFound'], [$wrong->getStatusCode(), $wrong->json('error.code')], 'Without the secret, no tag is asked and nothing tells the purchase is there.');
        $this->assertSame(PurchaseState::Open, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
    }

    public function test_completing_a_purchase_is_refused_from_a_tag_its_discount_changed_since_with_nothing_given_or_on_the_ledger(): void
    {
        $started = $this->purchases->made([3000]);
        $read = '/api/v1/purchases/'.$started->view->purchase->public_id.'?secret='.rawurlencode($started->secret);
        $path = '/api/v1/purchases/'.$started->view->purchase->public_id.'/complete';
        $free = $this->pricing->shareCode(1000000)->code;
        $this->setCode($started, $free)->assertStatus(200)->assertJsonPath('price.total.amount', 0);
        $ledger = [DB::table('invoices')->count(), DB::table('payments')->count(), DB::table('credits')->count()];

        $this->assertSame(428, $this->callOperation('POST', $path, ['secret' => $started->secret])->getStatusCode());
        $stale = $this->withTagOf($read, []);
        $this->clearCode($started)->assertStatus(200)->assertJsonPath('price.total.amount', 3000);
        $row = (array) DB::table('purchases')->where('id', $started->view->purchase->id)->first();

        $refused = $this->callOperation('POST', $path, ['secret' => $started->secret], $stale);
        $this->assertSame([412, 'changedSinceRead'], [$refused->getStatusCode(), $refused->json('error.code')]);
        $this->assertSame([$row, $ledger], [(array) DB::table('purchases')->where('id', $started->view->purchase->id)->first(), [DB::table('invoices')->count(), DB::table('payments')->count(), DB::table('credits')->count()]], 'Nothing is given, and nothing is on the ledger.');
        $this->assertSame(PurchaseState::Open, $this->app->make(Purchases::class)->stateOf($this->stand($started)));

        $this->setCode($started, $this->pricing->shareCode(1000000)->code)->assertStatus(200)->assertJsonPath('price.total.amount', 0);
        $completed = $this->callOperation('POST', $path, ['secret' => $started->secret], $this->withTagOf($read, []))->assertStatus(200);
        $this->assertSame($this->read($started)->json('etag'), $completed->json('etag'), 'It answers the purchase with its new tag.');
    }

    /**
     * Each guarded write of a purchase, the purchase's tag guarding what its buyer pays: another tab of the
     * same buyer sets a code on it meanwhile, so the price shown is not the price.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function purchaseWrites(): array
    {
        // Every purchase here is the one caller's, from one address.
        foreach ([RateLimitClass::PublicWriting, RateLimitClass::PublicReading] as $class) {
            $this->settings->set(RateLimitSettings::perSource($class), 1000);
        }
        /** @var array<string, StartedPurchase> $started */
        $started = [];
        /** @var array<string, string> $codes */
        $codes = [];
        $made = function (int $amount = 3000) use (&$started): string {
            $purchase = $this->purchases->made([$amount]);
            $read = '/api/v1/purchases/'.$purchase->view->purchase->public_id;
            $started[$read] = $purchase;

            return $read.'?secret='.rawurlencode($purchase->secret);
        };
        $of = static function (string $read) use (&$started): StartedPurchase {
            return $started[(string) parse_url($read, PHP_URL_PATH)];
        };
        $path = static fn (string $read): string => (string) parse_url($read, PHP_URL_PATH);
        $secret = static fn (string $read): string => $of($read)->secret;
        $meanwhile = function (string $read) use ($of): void {
            $this->setCode($of($read), $this->pricing->shareCode(1000000)->code)->assertStatus(200);
        };
        $stored = function (string $read) use ($of): array {
            $purchase = $of($read)->view->purchase;

            return [(array) DB::table('purchases')->where('id', $purchase->id)->first(), DB::table('purchase_lines')->where('purchase_id', $purchase->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(), DB::table('invoices')->count(), DB::table('payments')->count()];
        };
        $withCode = function () use ($made, $of): string {
            $read = $made();
            $this->setCode($of($read), $this->pricing->shareCode()->code)->assertStatus(200);

            return $read;
        };
        $withDonation = function () use ($made, $of): string {
            $read = $made();
            $this->setDonation($of($read), 500)->assertStatus(200);

            return $read;
        };

        return [
            'cancelPurchase' => ['record' => $made, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $path($read).'/cancellation', ['secret' => $secret($read)], $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
            'setPurchaseDiscountCode' => [
                'record' => function () use ($made, &$codes): string {
                    $read = $made();
                    $codes[$read] = $this->pricing->shareCode()->code;

                    return $read;
                },
                'write' => function (string $read, array $headers) use ($path, $secret, &$codes): TestResponse {
                    return $this->callOperation('PUT', $path($read).'/discountCode', ['secret' => $secret($read), 'code' => $codes[$read]], $headers);
                },
                'meanwhile' => $meanwhile,
                'stored' => $stored,
            ],
            'clearPurchaseDiscountCode' => ['record' => $withCode, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $path($read).'/discountCode?secret='.rawurlencode($secret($read)), null, $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
            'setPurchaseDonation' => ['record' => $made, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $path($read).'/donation', ['secret' => $secret($read), 'itemPriceId' => FakeDonationOffers::PRICE_ID, 'amount' => ['amount' => 700, 'currency' => self::CURRENCY]], $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
            'clearPurchaseDonation' => ['record' => $withDonation, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $path($read).'/donation?secret='.rawurlencode($secret($read)), null, $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
        ];
    }

    /**
     * Keep a code with a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @param  string  $code  The code as typed.
     * @return TestResponse<Response>
     */
    private function setCode(StartedPurchase $started, string $code): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$started->view->purchase->public_id.'/discountCode', ['secret' => $started->secret, 'code' => $code]);
    }

    /**
     * Take the code off a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @return TestResponse<Response>
     */
    private function clearCode(StartedPurchase $started): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/purchases/'.$started->view->purchase->public_id.'/discountCode?secret='.urlencode($started->secret));
    }

    /**
     * Add a donation to a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @param  int  $amount  The amount, in minor units.
     * @param  string  $currency  Its currency.
     * @return TestResponse<Response>
     */
    private function setDonation(StartedPurchase $started, int $amount, string $currency = self::CURRENCY): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$started->view->purchase->public_id.'/donation', ['secret' => $started->secret, 'itemPriceId' => FakeDonationOffers::PRICE_ID, 'amount' => ['amount' => $amount, 'currency' => $currency]]);
    }

    /**
     * Take the donation off a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @return TestResponse<Response>
     */
    private function clearDonation(StartedPurchase $started): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/purchases/'.$started->view->purchase->public_id.'/donation?secret='.urlencode($started->secret));
    }

    /**
     * How many claims of a code stand, released ones left out.
     *
     * @param  DiscountCode  $code  The code.
     */
    private function claimsOf(DiscountCode $code): int
    {
        return $this->stored(DiscountRedemption::class)->where('discount_code_id', $code->id)->whereNull('released_at')->count();
    }
}
