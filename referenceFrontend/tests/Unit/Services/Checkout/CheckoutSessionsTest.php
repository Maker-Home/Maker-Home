<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Checkout;

use App\ApiClient\CheckoutsPresentation;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\KeptCheckout;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * The checkouts a browser's session started (decisions 23 and 58 of the phase 2 plan): found by id or by
 * the value that names one on the way back, and by nothing else; kept whole across a read; the oldest let
 * go past the most one session keeps; and what is not of their form read as none.
 */
final class CheckoutSessionsTest extends TestCase
{
    private Store $session;

    private CheckoutSessions $checkouts;

    #[\Override]
    protected function setUp(): void
    {
        $this->session = new Store('test', new ArraySessionHandler(10));
        $this->checkouts = new CheckoutSessions($this->session);
    }

    /**
     * A checkout as a paying page keeps it.
     *
     * @param  string  $id  Its id.
     * @param  ?string  $state  The value that names it on the way back.
     */
    private static function kept(string $id, ?string $state = null): KeptCheckout
    {
        $presentation = CheckoutsPresentation::fromArray(['type' => 'fields', 'scripts' => [], 'hosts' => ['script' => ['js.example.com'], 'frame' => [], 'connect' => [], 'image' => [], 'style' => [], 'font' => []], 'settings' => ['checkout' => 'one'], 'address' => null, 'nonceAttribute' => null]);

        return new KeptCheckout($id, 'secretOf'.$id, $presentation, $state, '/portal/payments', 'Back to Billing', 'caseOne');
    }

    public function test_a_kept_checkout_is_found_by_its_id_whole(): void
    {
        $this->checkouts->keep(self::kept('checkoutOne'));

        $found = $this->checkouts->find('checkoutOne');

        $this->assertNotNull($found);
        $this->assertSame(self::kept('checkoutOne')->toArray(), $found->toArray());
        $this->assertNull($this->checkouts->find('checkoutTwo'));
    }

    public function test_a_checkout_is_found_by_its_state_on_the_way_back_and_never_by_a_blank_or_another(): void
    {
        $this->checkouts->keep(self::kept('checkoutOne', 'stateOfTheFirstCheckout'));
        $this->checkouts->keep(self::kept('checkoutTwo'));

        $this->assertSame('checkoutOne', $this->checkouts->findByReturnState('stateOfTheFirstCheckout')?->id);
        $this->assertNull($this->checkouts->findByReturnState(''));
        $this->assertNull($this->checkouts->findByReturnState('stateOfTheFirstCheckoutX'));
    }

    public function test_the_oldest_goes_past_the_most_one_session_keeps(): void
    {
        for ($count = 0; $count <= CheckoutSessions::MOST; $count++) {
            $this->checkouts->keep(self::kept('checkout'.$count));
        }

        $this->assertNull($this->checkouts->find('checkout0'));
        $this->assertNotNull($this->checkouts->find('checkout'.CheckoutSessions::MOST));
    }

    public function test_a_forgotten_checkout_is_not_found_and_what_is_not_of_the_form_is_none(): void
    {
        $this->checkouts->keep(self::kept('checkoutOne'));
        $this->checkouts->forget('checkoutOne');
        $this->session->put(CheckoutSessions::SESSION, ['bad' => ['id' => 'bad', 'etag' => '"r772bb54821e933fb7e0af181f375ed49"', 'secret' => 7], 'worse' => 'text']);

        $this->assertNull($this->checkouts->find('checkoutOne'));
        $this->assertNull($this->checkouts->find('bad'));
        $this->assertNull($this->checkouts->find('worse'));
    }

    public function test_a_retry_keeps_everything_but_how_it_is_shown(): void
    {
        $shown = self::kept('checkoutOne', 'aState')->shownAs(null);

        $this->assertNull($shown->presentation);
        $this->assertSame(['checkoutOne', 'secretOfcheckoutOne', 'aState', 'caseOne'], [$shown->id, $shown->secret, $shown->returnState, $shown->linkRecordId]);
    }
}
