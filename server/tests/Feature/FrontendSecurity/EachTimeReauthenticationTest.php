<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\Passkey;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\PasskeyAddress;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * The actions that change how a person signs in ask a reauthentication each time (docs/design.md SEC-59, R424): a
 * standing reauthentication given in the same browser and sign-in session, inside its hour, never covers one.
 */
final class EachTimeReauthenticationTest extends FrontendSecurityTestCase
{
    /**
     * The actions that change how the person signs in, each on the caller's own record.
     *
     * @return array<string, array{string, string, ?array<string, mixed>}>
     */
    public static function eachTimeActions(): array
    {
        return [
            'changing the password' => ['PUT', '/api/v1/people/{me}/password', ['password' => 'a new long password of mine']],
            'changing the sign-in address' => ['POST', '/api/v1/people/{me}/ownSignInAddressChanges', ['address' => 'new@example.org']],
            'setting up an authenticator' => ['POST', '/api/v1/people/{me}/authenticatorSetUps', []],
            'removing an authenticator' => ['DELETE', '/api/v1/people/{me}/authenticators/{authenticator}', null],
            'setting up a passkey' => ['POST', '/api/v1/people/{me}/passkeySetUps', []],
            'removing a passkey' => ['DELETE', '/api/v1/people/{me}/passkeys/{passkey}', null],
            'making new recovery codes' => ['POST', '/api/v1/people/{me}/recoveryCodeSets', []],
        ];
    }

    /**
     * @param  ?array<string, mixed>  $body
     */
    #[DataProvider('eachTimeActions')]
    public function test_a_standing_reauthentication_never_covers_an_action_that_changes_how_the_person_signs_in(string $method, string $path, ?array $body): void
    {
        $browser = $this->throughFrontend();
        $person = $browser['person'];
        if (str_contains($path, '{authenticator}')) {
            $path = str_replace('{authenticator}', (new Authenticator)->newQuery()->where('person_id', $person->id)->firstOrFail()->public_id, $path);
        }
        if (str_contains($path, '{passkey}')) {
            $path = str_replace('{passkey}', $this->passkeyOf($person)->public_id, $path);
        }
        $path = str_replace('{me}', $person->public_id, $path);
        $this->proven($browser['session'], 'chargeAccountNow', $browser['person']);

        $this->callOperation($method, $path, $body, $browser['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    /**
     * A passkey set up for the person, as the second factor's part registers one.
     *
     * @param  Person  $person  The person.
     */
    private function passkeyOf(Person $person): Passkey
    {
        $factors = $this->app->make(SecondFactorService::class);
        $this->app->instance('request', Request::create('/'));
        $device = new SoftwareAuthenticator($this->app->make(PasskeyAddress::class)->serverOrigin());
        $registration = $factors->beginPasskey($person);
        $setUp = $factors->registerPasskey($person, 'A key', $registration->kept, $device->register($registration->forBrowser));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);

        return $factors->findPasskey($person, $setUp->id->value) ?? throw new \LogicException('The passkey just made is on file.');
    }
}
