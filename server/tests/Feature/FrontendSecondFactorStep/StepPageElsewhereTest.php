<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use App\Models\People\Person;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\SecondFactor\FactorSetUp;
use Illuminate\Http\Request;
use Tests\Feature\SecondFactorPages\SecondFactorPagesTestCase;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * The server's step page says where a passkey of another address works (docs/design.md SEC-2, section 9
 * of the plan): a person whose passkeys were all made at a first-party frontend's address is offered a
 * recovery code and told, in one sentence, that their passkey works only on the sign-in pages where it
 * was made; a person with a passkey of the server's own address is not told so.
 */
final class StepPageElsewhereTest extends SecondFactorPagesTestCase
{
    /** The address of the frontend the passkey is made at. */
    private const string FRONTEND = 'https://frontend.example.org';

    public function test_a_person_whose_passkeys_belong_to_a_frontend_is_told_beside_the_recovery_code(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->passkeyAt($person, self::FRONTEND);
        $this->signInWithPassword($this->addressOf($person));

        $page = $this->browse('GET', '/signIn/secondFactor');

        $page->assertStatus(200)->assertSee('data-testid="passkeyElsewhere"', false)->assertSee('With a recovery code');
        $page->assertSee('Your passkey or security key was created on the sign-in pages at another address, and works only there.');
        $page->assertDontSee('With your passkey or security key');
    }

    public function test_a_person_with_a_passkey_of_the_servers_address_is_not_told(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->passkeyAt($person, null);
        $this->passkeyAt($person, self::FRONTEND);
        $this->signInWithPassword($this->addressOf($person));

        $page = $this->browse('GET', '/signIn/secondFactor');

        $page->assertStatus(200)->assertSee('With your passkey or security key')->assertDontSee('data-testid="passkeyElsewhere"', false);
    }

    /**
     * Register a passkey for a person at an address: a frontend's origin, or null for the server's own.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $origin  The frontend's origin; null for the server's pages.
     */
    private function passkeyAt(Person $person, ?string $origin): void
    {
        $request = Request::create('/', 'POST');
        if ($origin !== null) {
            $request->attributes->set(FirstPartyCall::ORIGIN_ATTRIBUTE, $origin);
        }
        $this->app->instance('request', $request);
        $device = new SoftwareAuthenticator($origin ?? rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Security key', $registration->kept, $device->register($registration->forBrowser)));
    }
}
