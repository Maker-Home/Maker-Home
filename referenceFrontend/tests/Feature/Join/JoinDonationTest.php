<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use App\Http\Controllers\Public\Join\ShowJoining;
use App\Http\Middleware\RespondToModal;
use App\Services\Purchases\DonationLine;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * A donation on the join page (docs/design.md PAY-18), with the client faked: under the discount code, a
 * choice sends the donation with the session's secret, an amount of the giver's choosing with it in minor
 * units, and the page draws the donation's line and the total as the server answered them, the Pay
 * button's amount with them; "No donation" takes it off. Each press acts in place.
 */
final class JoinDonationTest extends JoinTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->respond('GET', '/api/v1/items', 200, A::list([S::item('fund', 'General fund', ['donation' => true, 'numbered' => false, 'units' => null, 'freeUnits' => null, 'waitlistLength' => null, 'takenBy' => 'anyone',
            'prices' => [['id' => A::id('giveOther'), 'etag' => '"r16e3909f8d35ce045ea1815843ad5cb1"', 'term' => 'once', 'price' => null, 'offered' => true]]])]));
        $this->keepPurchase();
    }

    public function test_other_amount_sets_the_donation_in_place_and_the_page_draws_its_line_and_the_new_total(): void
    {
        $this->api->respond('PUT', $this->purchaseApi().'/donation', 200, $this->given(true));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->given(true));

        $response = $this->call('PUT', $this->purchasePath().'/donation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DonationLine::PRICE_FIELD => A::id('giveOther'), DonationLine::AMOUNT_FIELD => '12.50'], [], [],
            InPlace::pressed(ShowJoining::PRICE, url($this->purchasePath())));

        $response->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $this->purchasePath());
        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'itemPriceId' => A::id('giveOther'), 'amount' => ['amount' => 1250, 'currency' => 'USD']], $this->api->callsTo('PUT', $this->purchaseApi().'/donation')[0]['body']);
        $parts = InPlace::parts((string) $this->get($this->purchasePath(), InPlace::read(ShowJoining::PRICE))->assertOk()->getContent(), ShowJoining::PRICE);
        $this->assertInOrder($parts['joinPrice'], ['Donation: General fund', '$12.50', 'Total', '$62.50', DonationLine::TITLE, DonationLine::OTHER, '>'.DonationLine::NONE.'</button>']);
        $this->assertStringContainsString('Pay $62.50</button>', $parts['joinPay']);
    }

    public function test_no_donation_clears_it_in_place_and_the_page_draws_the_total_again(): void
    {
        $this->api->respond('DELETE', $this->purchaseApi().'/donation', 200, $this->given(false));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->given(false));

        $response = $this->call('DELETE', $this->purchasePath().'/donation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::pressed(ShowJoining::PRICE, url($this->purchasePath())));

        $response->assertNoContent();
        $this->assertSame(self::PURCHASE_SECRET, $this->api->callsTo('DELETE', $this->purchaseApi().'/donation')[0]['query']['secret'] ?? null);
        $parts = InPlace::parts((string) $this->get($this->purchasePath(), InPlace::read(ShowJoining::PRICE))->assertOk()->getContent(), ShowJoining::PRICE);
        $this->assertStringNotContainsString('Donation: ', $parts['joinPrice']);
        $this->assertStringNotContainsString('>'.DonationLine::NONE.'</button>', $parts['joinPrice']);
        $this->assertStringContainsString('Pay $50.00</button>', $parts['joinPay']);
    }

    public function test_an_amount_that_cannot_be_read_is_sent_to_nobody_and_said_under_the_line(): void
    {
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->given(false));

        $this->put($this->purchasePath().'/donation', ['idempotencyKey' => str_repeat('ab', 16), DonationLine::PRICE_FIELD => A::id('giveOther'), DonationLine::AMOUNT_FIELD => 'lots'])->assertRedirect($this->purchasePath());

        $this->assertSame([], $this->api->callsTo('PUT', $this->purchaseApi().'/donation'));
        $price = InPlace::part((string) $this->get($this->purchasePath())->assertOk()->getContent(), 'joinPrice');
        $this->assertInOrder($price, [DonationLine::OTHER, 'value="lots"', 'data-testid="donationLineRefused"', 'Enter an amount greater than zero']);
    }

    /**
     * The joining, open with its agreement signed, at $50, with or without a $12.50 donation.
     *
     * @param  bool  $donation  Whether the donation is on.
     * @return array<string, mixed>
     */
    private function given(bool $donation): array
    {
        $purchase = $this->purchase('open', [self::asked(signed: true)]);
        if (! $donation) {
            return $purchase;
        }
        $gift = ['amount' => 1250, 'currency' => 'USD'];
        $total = ['amount' => 6250, 'currency' => 'USD'];
        $purchase['price']['lines'][] = ['type' => 'donation', 'forId' => A::id('fund'), 'words' => 'General fund', 'listPrice' => $gift, 'adjustments' => [], 'beforeTax' => $gift, 'taxes' => [], 'total' => $gift];
        $purchase['price'] = [...$purchase['price'], 'beforeTax' => $total, 'total' => $total];

        return ['etag' => '"ra3f4dc480de022c8894812898619c4dd"', ...$purchase, 'amountDue' => $total];
    }
}
