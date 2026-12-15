<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use Tests\ApiTestCase;

/**
 * A person's own earlier purchase with a walk-in code is let go before the code is asked
 * (docs/design.md EVT-40, EVT-3): a member who pays by another card and presses again, a visitor who sends
 * the purchase they replace, and a member who opened a purchase and then registers by saved method each
 * keep the code's one seat. The code's read tells the person whose open purchase holds it that they may
 * still register with it.
 */
final class WalkInLettingGoTest extends WalkInsTestCase
{
    public function test_a_callers_own_earlier_purchase_with_the_code_is_let_go_before_the_code_is_asked(): void
    {
        $session = $this->openClass(seats: 1);
        $this->registrations->registered($session, $this->member());

        $code = $this->code($session);
        $member = $this->member();
        $this->answered($this->buyWith($session, $code, $member), 201, 'a member by another card');
        $this->answered($this->buyWith($session, $code, $member), 201, 'the same member presses again');

        $code = $this->code($session);
        $first = $this->answered($this->buyWith($session, $code), 201, 'a visitor');
        $replacing = ['replacementFor' => ['purchaseId' => (string) $first->json('purchase.id'), 'secret' => (string) $first->json('secret')]];
        $this->answered($this->buyWith($session, $code, more: $replacing), 201, 'the visitor replaces their purchase');

        $code = $this->code($session);
        $saved = $this->member();
        $this->answered($this->buyWith($session, $code, $saved), 201, 'a member opens a purchase');
        $this->answered($this->registerWith($saved, $session, $code), 201, 'then registers by saved method');
    }

    public function test_the_read_tells_the_person_whose_open_purchase_holds_the_code_that_they_may_register(): void
    {
        $session = $this->openClass(seats: 1);
        $this->registrations->registered($session, $this->member());
        $code = $this->code($session);
        $member = $this->member();
        $this->answered($this->buyWith($session, $code, $member), 201, 'a member by another card');
        $path = '/api/v1/walkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']);

        $read = $this->callOperation('GET', $path, headers: $this->signedIn(person: $member)[1])->assertStatus(200)->assertJsonPath('status', 'paying');
        $this->assertSame(['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []], ApiTestCase::withoutTags($read->json('yours')));
        $other = $this->callOperation('GET', $path, headers: $this->signedIn(person: $this->member())[1])->assertStatus(200);
        $this->assertFalse($other->json('yours.mayRegister'), 'Anyone else waits for it.');
    }
}
