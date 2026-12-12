<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\ListedPaymentMethod;
use App\Contracts\Capabilities\PaymentMethodPage;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Plugins\AffiniPay\GatewayApi;

/**
 * The listing of the cards already saved in the account (docs/design.md MIG-12), written for adopting
 * them and not yet offered by the plugin: it reads every card a page at a time, with its hints and who
 * it belongs to as far as the card says, and holds no card number.
 */
final class SavedCardsTest extends TestCase
{
    /**
     * Every saved card is read a page at a time with its hints.
     */
    public function test_every_saved_card_is_read_a_page_at_a_time_with_its_hints(): void
    {
        $harness = new AffiniPayHarness;
        $tokens = [];
        $references = [];
        foreach (['one', 'two', 'three'] as $name) {
            $references[] = $reference = "card-{$name}-".AffiniPayHarness::randomPart();
            $saved = $harness->complete($reference, 0, true, $harness->gateway->issueToken());
            $this->assertNotInstanceOf(Refusal::class, $saved);
            $tokens[] = $saved->savedMethod?->token;
        }

        $first = $harness->savedCards()->page(new PaymentPageRequest(null, 2));
        $this->assertInstanceOf(PaymentMethodPage::class, $first);
        $second = $harness->savedCards()->page(new PaymentPageRequest($first->nextCursor, 2));
        $this->assertInstanceOf(PaymentMethodPage::class, $second);

        $this->assertSame('2', $first->nextCursor);
        $this->assertNull($second->nextCursor);
        $listed = [...$first->methods, ...$second->methods];
        $this->assertSame($tokens, array_map(static fn (ListedPaymentMethod $method): string => $method->method->token, $listed));
        $this->assertSame([$references[0], '4242', 'Sample Payer'], [$listed[0]->providerCustomerReference, $listed[0]->method->lastFour, $listed[0]->payerName]);
    }

    /**
     * A card saved with no reference is listed under a customer reference that is not its token.
     */
    public function test_a_card_saved_with_no_reference_is_listed_under_a_customer_reference_that_is_not_its_token(): void
    {
        $harness = new AffiniPayHarness;
        $card = (new GatewayApi($harness->gateway->http, $harness->log))->post('/v1/cards', ['token_id' => $harness->gateway->issueToken()], RecordedGateway::SECRET_KEY)->record();
        $this->assertNotNull($card);

        $page = $harness->savedCards()->page(new PaymentPageRequest);

        $this->assertInstanceOf(PaymentMethodPage::class, $page);
        $this->assertCount(1, $page->methods);
        $listed = $page->methods[0];
        $this->assertSame($card['id'], $listed->method->token);
        $this->assertStringNotContainsString((string) $card['id'], $listed->providerCustomerReference, 'A card\'s id is its token, which nothing but the method itself carries.');
        $this->assertSame($listed->providerCustomerReference, $harness->savedCards()->page(new PaymentPageRequest)->methods[0]->providerCustomerReference ?? null, 'The same card is listed under the same customer reference each time.');
    }

    /**
     * A cursor it did not give is refused without calling the gateway.
     */
    public function test_a_cursor_it_did_not_give_is_refused_without_calling_the_gateway(): void
    {
        $harness = new AffiniPayHarness;

        $page = $harness->savedCards()->page(new PaymentPageRequest('elsewhere', 2));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::InvalidArgument, $page->code);
        $this->assertSame([], $harness->gateway->requests());
    }

    /**
     * A gateway that cannot list is unavailable.
     */
    public function test_a_gateway_that_cannot_list_is_unavailable(): void
    {
        $harness = new AffiniPayHarness;
        $harness->gateway->failing = true;

        $page = $harness->savedCards()->page(new PaymentPageRequest);

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::Unavailable, $page->code);
    }
}
