<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Support\Contract\AtMost;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * A person sets up at most a hundred authenticator apps and registers at most a hundred passkeys and security keys, and one
 * past either is refused and kept nowhere (SEC-2).
 */
final class SecondFactorLimitsTest extends SecondFactorTestCase
{
    public function test_an_authenticator_app_past_the_most_is_refused(): void
    {
        $person = $this->withAuthenticator()['person'];
        for ($made = 1; $made < AtMost::MOST_IN_RECORD; $made++) {
            $secret = $this->factors->newAuthenticator($person)->secret;
            $this->assertNotInstanceOf(Refusal::class, $this->factors->setUpAuthenticator($person, 'App '.$made, $secret, $this->codes->getCurrentOtp($secret)));
        }

        $secret = $this->factors->newAuthenticator($person)->secret;
        $refused = $this->factors->setUpAuthenticator($person, 'One more', $secret, $this->codes->getCurrentOtp($secret));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('You can\'t set up more than 100 authenticator apps. Remove one before you add another.', $refused->message);
        $this->assertCount(AtMost::MOST_IN_RECORD, $this->factors->authenticatorsOf($person));
    }

    public function test_a_passkey_past_the_most_is_refused(): void
    {
        $person = $this->people->withSignIn();
        $origin = rtrim((string) config('app.url'), '/');
        for ($made = 0; $made < AtMost::MOST_IN_RECORD; $made++) {
            $registration = $this->factors->beginPasskey($person);
            $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Key '.$made, $registration->kept, (new SoftwareAuthenticator($origin))->register($registration->forBrowser)));
        }

        $registration = $this->factors->beginPasskey($person);
        $refused = $this->factors->registerPasskey($person, 'One more', $registration->kept, (new SoftwareAuthenticator($origin))->register($registration->forBrowser));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('You can\'t register more than 100 passkeys and security keys. Remove one before you add another.', $refused->message);
        $this->assertCount(AtMost::MOST_IN_RECORD, $this->factors->passkeysOf($person));
    }
}
