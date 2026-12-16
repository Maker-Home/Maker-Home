<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\NonmemberSide;
use App\Http\Middleware\RespondToModal;
use App\Services\Purchases\DonationLine;
use Carbon\CarbonImmutable;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;

/**
 * A donation on a session's held seats (docs/design.md PAY-18), for a visitor, with the client faked: a
 * choice under the discount code sends the donation with the secret this browser keeps, and the side
 * draws the donation's line and the total as the server answered them, its Pay button's amount with them;
 * "No donation" takes it off. Each press acts in place.
 */
final class HeldSeatsDonationTest extends PortalTestCase
{
    /** The purchase's secret, as the server shows it once. */
    private const string SECRET = 'aPurchaseSecretOfAtLeastOneHundredTwentyEightBitsXyz';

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
        $this->api->respond('GET', '/api/v1/items', 200, A::list([S::item('fund', 'General fund', ['donation' => true, 'numbered' => false, 'units' => null, 'freeUnits' => null, 'waitlistLength' => null, 'takenBy' => 'anyone',
            'prices' => [['id' => A::id('giveFive'), 'etag' => '"r16e3909f8d35ce045ea1815843ad5cb1"', 'term' => 'once', 'price' => S::money(500), 'offered' => true]]])]));
        $this->withSession([HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $this->purchaseId, 'secret' => self::SECRET, 'children' => 0]]]);
    }

    public function test_a_choice_sets_the_donation_in_place_and_the_side_draws_its_line_and_the_new_total(): void
    {
        $this->api->respond('PUT', $this->purchaseApi().'/donation', 200, $this->purchase(true));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase(true));

        $response = $this->call('PUT', $this->path().'/purchases/'.$this->purchaseId.'/donation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DonationLine::PRICE_FIELD => A::id('giveFive')], [], [],
            InPlace::pressed(NonmemberSide::PART, url($this->path())));

        $response->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url($this->path()));
        $this->assertSame(['secret' => self::SECRET, 'itemPriceId' => A::id('giveFive')], $this->api->callsTo('PUT', $this->purchaseApi().'/donation')[0]['body']);
        $side = $this->side();
        $this->assertInOrder($side, ['$40.00', 'Donation: General fund', '$5.00', 'data-mh-target="'.NonmemberSide::PART.'"', DonationLine::TITLE, '>'.DonationLine::NONE.'</button>', '>Pay $40.00</button>']);
        $this->assertStringNotContainsString(self::SECRET, $side);
    }

    public function test_no_donation_clears_it_in_place_and_the_side_draws_the_total_again(): void
    {
        $this->api->respond('DELETE', $this->purchaseApi().'/donation', 200, $this->purchase(false));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase(false));

        $response = $this->call('DELETE', $this->path().'/purchases/'.$this->purchaseId.'/donation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::pressed(NonmemberSide::PART, url($this->path())));

        $response->assertNoContent();
        $this->assertSame(self::SECRET, $this->api->callsTo('DELETE', $this->purchaseApi().'/donation')[0]['query']['secret'] ?? null);
        $side = $this->side();
        $this->assertInOrder($side, [DonationLine::TITLE, '$5.00', '>Pay $35.00</button>']);
        $this->assertStringNotContainsString('Donation: ', $side);
        $this->assertStringNotContainsString('>'.DonationLine::NONE.'</button>', $side);
    }

    public function test_a_refusal_is_drawn_under_the_line_in_the_servers_words(): void
    {
        $this->api->respond('PUT', $this->purchaseApi().'/donation', 422, A::refusal('unknownReference', 'This donation is not offered.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase(false));

        $this->put($this->path().'/purchases/'.$this->purchaseId.'/donation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), DonationLine::PRICE_FIELD => A::id('giveFive')])->assertRedirect($this->path());

        $side = $this->side();
        $this->assertInOrder($side, [DonationLine::TITLE, 'data-testid="donationLineRefused"', 'This donation is not offered.', '>Pay $35.00</button>']);
        $this->assertStringNotContainsString('data-testid="eventNonmemberRefused"', $side, 'The refusal is under its line, not at the top of the side.');
    }

    /**
     * The nonmember's side, as the session's page draws it now.
     */
    private function side(): string
    {
        return InPlace::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), NonmemberSide::PART);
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
     * The purchase as the server answers it: open, one seat held at $35, with or without a $5 donation.
     *
     * @param  bool  $donation  Whether the donation is on.
     * @return array<string, mixed>
     */
    private function purchase(bool $donation): array
    {
        $seat = C::money(3500);
        $gift = C::money(500);
        $total = C::money($donation ? 4000 : 3500);
        $lines = [['type' => 'classSeat', 'forId' => $this->sessionId, 'words' => 'A seat', 'listPrice' => $seat, 'adjustments' => [], 'beforeTax' => $seat, 'taxes' => [], 'total' => $seat]];
        if ($donation) {
            $lines[] = ['type' => 'donation', 'forId' => A::id('fund'), 'words' => 'General fund', 'listPrice' => $gift, 'adjustments' => [], 'beforeTax' => $gift, 'taxes' => [], 'total' => $gift];
        }

        return CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"r38d35d659da32bb4978e63758cba4437"', 'type' => 'registration', 'state' => 'open',
            'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
            'subject' => ['type' => 'event', 'id' => $this->sessionId, 'etag' => '"r1cdc15bfd169b1b177224610c9847d5d"', 'name' => 'Sample class'],
            'quantity' => 1,
            'price' => ['lines' => $lines, 'beforeTax' => $total, 'tax' => C::money(0), 'total' => $total],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments',
            'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null,
        ]);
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
