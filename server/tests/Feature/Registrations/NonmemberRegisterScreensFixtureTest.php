<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use Database\Fixtures\NonmemberRegisterScreensFixture;

/**
 * The fixture the browser specs of a nonmember's confirmation pages build with (docs/codingStandards.md,
 * Tests): it makes a registration a nonmember bought with nothing to pay, by a buyer nobody signs in as,
 * and its two links as the frontend's paths; the link that manages it reads that one registration, the
 * link that proves its address is of its own type, and a second call makes a set of its own.
 */
final class NonmemberRegisterScreensFixtureTest extends EventPurchasesTestCase
{
    public function test_it_makes_a_registration_bought_with_nothing_to_pay_and_the_two_links_of_its_confirmation(): void
    {
        $fixture = $this->app->make(NonmemberRegisterScreensFixture::class);

        $made = $fixture->confirmationLinks();
        $again = $fixture->confirmationLinks();

        $registration = $this->stored(Registration::class)->where('public_id', $made['registrationId'])->sole();
        $this->assertNotNull($registration->confirmed_at, 'It is registered.');
        $this->assertNotNull($this->stored(Purchase::class)->whereKey($registration->purchase_id)->sole()->completed_at);
        $this->assertStringStartsWith('/registrations/manage?secret=', $made['manage']);
        $this->assertStringStartsWith('/registrations/confirmAddress?secret=', $made['confirm']);
        $this->assertNotSame($made['registrationId'], $again['registrationId'], 'A second call makes its own.');

        $manage = $this->exchanged($this->secretIn(self::FRONTEND.$made['manage'], '/registrations/manage'));
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$made['registrationId'], headers: $manage)->assertStatus(200)
            ->assertJsonPath('state', 'confirmed')->assertJsonPath('person', null);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$again['registrationId'], headers: $manage)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $confirm = $this->exchanged($this->secretIn(self::FRONTEND.$made['confirm'], '/registrations/confirmAddress'));
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$made['registrationId'], headers: $confirm)->assertStatus(403);
    }
}
