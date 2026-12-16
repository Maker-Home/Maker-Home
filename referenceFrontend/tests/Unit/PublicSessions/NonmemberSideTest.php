<?php

declare(strict_types=1);

namespace Tests\Unit\PublicSessions;

use App\ApiClient\ApiClient;
use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\NonmemberSide;
use App\Http\Controllers\Public\Sessions\NonmemberSides;
use App\Services\Admin\OrganizationTime;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\KeptCheckout;
use App\Support\Addresses\Addresses;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeApiTransport;

/**
 * The nonmember's side in words (docs/design.md EVT-4, D214, D243): its title by state and the seats
 * held, whether an agreement still to sign holds the button back, for whom each agreement is signed; and
 * the seats a browser holds, kept by session with their secret, found only by the id kept, and forgotten.
 */
final class NonmemberSideTest extends TestCase
{
    public function test_the_title_says_register_here_then_the_seat_or_seats_held_then_registered(): void
    {
        $this->assertSame('Not a member? Register here', (new NonmemberSide(NonmemberSide::FORM, '', null, null))->title());
        $this->assertSame('Your seat is held', (new NonmemberSide(NonmemberSide::HELD, '', null, null, seats: 1))->title());
        $this->assertSame('Your seats are held', (new NonmemberSide(NonmemberSide::HELD, '', null, null, seats: 3))->title());
        $this->assertSame('You are registered', (new NonmemberSide(NonmemberSide::DONE, '', null, null))->title());
    }

    public function test_an_agreement_a_guardian_signs_is_not_the_buyers_to_sign(): void
    {
        $side = new NonmemberSide(NonmemberSide::HELD, '', null, null, agreements: [['label' => 'Liability waiver, for you', 'href' => '/sign', 'signed' => false, 'required' => false, 'guardianSigns' => true]]);

        $this->assertFalse($side->toSign());
        $this->assertFalse($side->mustSign());
    }

    public function test_only_an_agreement_that_must_be_signed_and_is_not_holds_the_button_back(): void
    {
        $agreement = static fn (bool $required, bool $signed): array => ['label' => 'Liability waiver, for you', 'href' => '/sign', 'signed' => $signed, 'required' => $required, 'guardianSigns' => false];

        $later = new NonmemberSide(NonmemberSide::HELD, '', null, null, agreements: [$agreement(false, false)]);
        $must = new NonmemberSide(NonmemberSide::HELD, '', null, null, agreements: [$agreement(true, false), $agreement(false, true)]);
        $signed = new NonmemberSide(NonmemberSide::HELD, '', null, null, agreements: [$agreement(true, true)]);

        $this->assertFalse($later->mustSign());
        $this->assertTrue($later->toSign());
        $this->assertTrue($must->mustSign());
        $this->assertFalse($signed->mustSign());
        $this->assertFalse($signed->toSign());
    }

    public function test_for_whom_names_the_buyer_a_child_and_each_of_several_by_place(): void
    {
        $this->assertSame('for you', NonmemberSides::forWhom(0, 2));
        $this->assertSame('for your child', NonmemberSides::forWhom(1, 1));
        $this->assertSame('for your first child', NonmemberSides::forWhom(1, 2));
        $this->assertSame('for your second child', NonmemberSides::forWhom(2, 3));
    }

    public function test_the_done_step_names_the_address_typed_or_your_email_address(): void
    {
        $this->assertSame('Open the email we sent to visitor@example.org. '.NonmemberSide::DONE_WORDS, (new NonmemberSide(NonmemberSide::DONE, '', null, null, email: 'visitor@example.org'))->doneWords());
        $this->assertSame('Open the email we sent to your email address. '.NonmemberSide::DONE_WORDS, (new NonmemberSide(NonmemberSide::DONE, '', null, null))->doneWords());
    }

    public function test_held_seats_are_kept_by_event_found_only_by_the_id_kept_and_forgotten(): void
    {
        $held = $this->held(new Store('test', new ArraySessionHandler(10)));

        $held->keep('eventOne', 'purchaseOne', 'secretOne', 1, 'visitor@example.org');
        $held->keep('eventTwo', 'purchaseTwo', 'secretTwo', 0, null);

        $this->assertSame(['purchaseId' => 'purchaseOne', 'secret' => 'secretOne', 'children' => 1, 'email' => 'visitor@example.org', 'settledAt' => null], $held->find('eventOne'));
        $this->assertNull($held->find('eventTwo')['email'] ?? null);
        $this->assertSame('secretTwo', $held->secretOf('eventTwo', 'purchaseTwo'));
        $this->assertNull($held->secretOf('eventTwo', 'purchaseOne'), 'Another purchase\'s id finds nothing.');
        $held->forget('eventOne');
        $this->assertNull($held->find('eventOne'));
        $this->assertNotNull($held->find('eventTwo'));
    }

    public function test_a_browser_keeps_a_few_and_the_oldest_goes_first(): void
    {
        $held = $this->held(new Store('test', new ArraySessionHandler(10)));
        for ($session = 0; $session <= HeldPurchases::MOST; $session++) {
            $held->keep('event'.$session, 'purchase'.$session, 'secret'.$session, 0, null);
        }

        $this->assertNull($held->find('event0'));
        $this->assertNotNull($held->find('event'.HeldPurchases::MOST));
    }

    public function test_a_settled_purchase_is_shown_for_a_while_from_its_first_draw_then_forgotten_with_its_checkouts(): void
    {
        $sessionStore = new Store('test', new ArraySessionHandler(10));
        $held = $this->held($sessionStore);
        $checkouts = new CheckoutSessions($sessionStore);
        $held->keep('eventOne', 'purchaseOne', 'secretOne', 0, 'visitor@example.org');
        $checkouts->keep(new KeptCheckout('checkoutOne', 'checkoutSecret', null, null, '/sessions/eventOne', 'Back to the session'));
        $checkouts->keep(new KeptCheckout('checkoutTwo', 'checkoutSecret', null, null, '/sessions/eventTwo', 'Back to the session'));

        $this->assertTrue($held->stillShown('eventOne', 1000), 'Its first draw.');
        $this->assertTrue($held->stillShown('eventOne', 1000 + HeldPurchases::SETTLED_SECONDS - 1), 'A reload says it again.');
        $this->assertNotNull($held->find('eventOne'));
        $this->assertFalse($held->stillShown('eventOne', 1000 + HeldPurchases::SETTLED_SECONDS), 'Then it is forgotten.');
        $this->assertNull($held->find('eventOne'));
        $this->assertNull($checkouts->find('checkoutOne'), 'Its checkouts go with it.');
        $this->assertNotNull($checkouts->find('checkoutTwo'), 'Another session\'s stay.');
    }

    /**
     * The seats held, kept in a session, whose session's page is its path.
     *
     * @param  Store  $sessionStore  The session.
     */
    private function held(Store $sessionStore): HeldPurchases
    {
        $urls = $this->createStub(UrlGenerator::class);
        $urls->method('route')->willReturnCallback(static fn (string $name, mixed $parameters = []): string => '/sessions/'.(is_array($parameters) && is_string($parameters['sessionId'] ?? null) ? $parameters['sessionId'] : ''));

        return new HeldPurchases($sessionStore, new CheckoutSessions($sessionStore), new Addresses($urls, new OrganizationTime(new ApiClient(new FakeApiTransport([]))), new Request));
    }
}
