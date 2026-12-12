<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Enums\SecondFactor\SecondFactorType;
use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use App\Support\FirstParty\FrontendOrigin;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\PasskeyAddress;
use Illuminate\Http\Request;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * A passkey belongs to the address it was made at (docs/design.md SEC-2, R274): a first-party frontend's,
 * which the first-party step keeps on the request, or the server's own. A check offers, challenges and
 * accepts only the passkeys of the request's address; whether a person has a second factor counts them
 * all, so a person whose passkeys belong elsewhere is offered a recovery code and never let through on one
 * factor. The address is read from the request at each call, never from shared configuration, so one
 * process serves a frontend's request and then a page's, each for its own address.
 */
final class PasskeyAddressTest extends SecondFactorTestCase
{
    /** The frontend's address as the first-party step keeps it. */
    private const string FRONTEND = 'https://front.example.org';

    public function test_a_passkey_made_through_a_frontend_belongs_to_the_frontends_address_and_one_made_on_the_pages_to_the_servers(): void
    {
        $person = $this->people->withSignIn();

        $this->atFrontend('https://Front.Example.org:443');
        $front = $this->register($person, new SoftwareAuthenticator(self::FRONTEND));
        $this->atServer();
        $server = $this->register($person, new SoftwareAuthenticator($this->serverOrigin()));

        $this->assertSame(self::FRONTEND, $front->origin, 'The record names the frontend\'s address in canonical form.');
        $this->assertSame($this->serverOrigin(), $server->origin);
        $this->assertSame([$front->public_id, $server->public_id], array_map(static fn (Passkey $key): string => $key->public_id, $this->factors->passkeysOf($person)), 'The list of a person\'s passkeys holds every address\'s.');
        $this->assertSame([$server->public_id], array_map(static fn (Passkey $key): string => $key->public_id, $this->factors->passkeysHere($person)));
        $this->assertTrue($this->factors->worksHere($server));
        $this->assertFalse($this->factors->worksHere($front));
    }

    public function test_the_options_name_the_requests_address_as_the_relying_party_and_allow_and_leave_out_only_its_keys(): void
    {
        $person = $this->people->withSignIn();
        $this->atFrontend(self::FRONTEND);
        $frontDevice = new SoftwareAuthenticator(self::FRONTEND);
        $this->register($person, $frontDevice);
        $this->atServer();
        $serverDevice = new SoftwareAuthenticator($this->serverOrigin());
        $this->register($person, $serverDevice);

        $this->atFrontend(self::FRONTEND);
        $registration = $this->factors->beginPasskey($person)->forBrowser;
        $challenge = $this->checks->beginPasskeyCheck($person)->forBrowser;

        $this->assertSame('front.example.org', $this->relyingPartyOf($registration));
        $this->assertSame([$frontDevice->credentialId()], $this->credentialIds($registration['excludeCredentials'] ?? []));
        $this->assertSame('front.example.org', $challenge['rpId'] ?? null);
        $this->assertSame([$frontDevice->credentialId()], $this->credentialIds($challenge['allowCredentials'] ?? []));

        $this->atServer();
        $challenge = $this->checks->beginPasskeyCheck($person)->forBrowser;
        $this->assertSame((string) parse_url($this->serverOrigin(), PHP_URL_HOST), $challenge['rpId'] ?? null);
        $this->assertSame([$serverDevice->credentialId()], $this->credentialIds($challenge['allowCredentials'] ?? []));
    }

    public function test_a_passkey_of_the_frontend_answers_there_and_is_refused_at_the_servers_address_whatever_the_answer_says(): void
    {
        $person = $this->people->withSignIn();
        $device = new SoftwareAuthenticator(self::FRONTEND);
        $this->atFrontend(self::FRONTEND);
        $this->register($person, $device);

        $here = $this->checks->beginPasskeyCheck($person);
        $this->assertTrue($this->checks->checkPasskey($this->browserSession($person), $here->kept, $device->answer($here->forBrowser)));

        $this->atServer();
        $serverHost = (string) parse_url($this->serverOrigin(), PHP_URL_HOST);
        foreach ([[null, 'as the frontend'], [$this->serverOrigin(), 'as the server\'s own origin']] as [$origin, $why]) {
            $there = $this->checks->beginPasskeyCheck($person);
            $refused = $this->checks->checkPasskey($this->browserSession($person), $there->kept, $device->answer([...$there->forBrowser, 'rpId' => $serverHost], $origin));
            $this->assertInstanceOf(Refusal::class, $refused, 'A frontend\'s passkey answering at the server\'s address '.$why.' is refused.');
            $this->assertArrayHasKey('passkey', $refused->fields);
        }
        $fromServerPage = $this->checks->beginPasskeyCheck($person);
        $this->atFrontend(self::FRONTEND);
        $refused = $this->checks->checkPasskey($this->browserSession($person), $fromServerPage->kept, $device->answer($fromServerPage->forBrowser));
        $this->assertInstanceOf(Refusal::class, $refused, 'A challenge made for the server\'s address is not answered at the frontend\'s.');
    }

    public function test_options_made_for_one_address_register_nothing_at_another(): void
    {
        $person = $this->people->withSignIn();
        $this->atServer();
        $registration = $this->factors->beginPasskey($person);

        $this->atFrontend(self::FRONTEND);
        $refused = $this->factors->registerPasskey($person, 'Key', $registration->kept, (new SoftwareAuthenticator(self::FRONTEND))->register($registration->forBrowser));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertArrayHasKey('passkey', $refused->fields);
        $this->assertSame([], $this->factors->passkeysOf($person));
    }

    public function test_a_person_whose_passkeys_all_belong_elsewhere_has_a_second_factor_is_offered_a_recovery_code_and_is_told(): void
    {
        $person = $this->people->withSignIn();
        $this->atFrontend(self::FRONTEND);
        $registration = $this->factors->beginPasskey($person);
        $setUp = $this->factors->registerPasskey($person, 'Phone', $registration->kept, (new SoftwareAuthenticator(self::FRONTEND))->register($registration->forBrowser));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);
        $this->assertSame([SecondFactorType::PasskeyOrSecurityKey, SecondFactorType::RecoveryCode], $this->checks->listFactors($person));
        $this->assertFalse($this->checks->hasPasskeysElsewhere($person));

        $this->atServer();

        $this->assertTrue($this->factors->isSetUp($person), 'A passkey of another address is still a second factor.');
        $this->assertTrue($this->checks->hasPasskeysElsewhere($person));
        $this->assertSame([SecondFactorType::RecoveryCode], $this->checks->listFactors($person), 'No passkey is offered here, and a recovery code is.');
        $this->assertTrue($this->checks->checkRecoveryCode($this->browserSession($person), $setUp->recoveryCodes[0]));

        foreach (array_slice($setUp->recoveryCodes, 1) as $code) {
            $this->assertTrue($this->checks->checkRecoveryCode($person, $code));
        }
        $this->assertSame([], $this->checks->listFactors($person), 'With no code left there is no way here at all.');
        $this->assertTrue($this->factors->isSetUp($person), 'And the person still has a factor: nobody is let through on one.');
    }

    public function test_a_person_with_no_passkey_has_none_elsewhere(): void
    {
        $setUp = $this->withAuthenticator();

        $this->assertFalse($this->checks->hasPasskeysElsewhere($setUp['person']));
        $this->atFrontend(self::FRONTEND);
        $this->assertFalse($this->checks->hasPasskeysElsewhere($setUp['person']));
        $this->assertSame([SecondFactorType::AuthenticatorCode, SecondFactorType::RecoveryCode], $this->checks->listFactors($setUp['person']));
    }

    public function test_one_process_checks_a_frontends_call_and_then_a_pages_each_for_its_own_address(): void
    {
        $person = $this->people->withSignIn();
        $frontDevice = new SoftwareAuthenticator(self::FRONTEND);
        $serverDevice = new SoftwareAuthenticator($this->serverOrigin());
        $this->atFrontend(self::FRONTEND);
        $this->register($person, $frontDevice);
        $this->atServer();
        $this->register($person, $serverDevice);

        $this->atFrontend(self::FRONTEND);
        $front = $this->checks->beginPasskeyCheck($person);
        $this->assertTrue($this->checks->checkPasskey($this->browserSession($person), $front->kept, $frontDevice->answer($front->forBrowser)));
        $this->atServer();
        $page = $this->checks->beginPasskeyCheck($person);
        $this->assertTrue($this->checks->checkPasskey($this->browserSession($person), $page->kept, $serverDevice->answer($page->forBrowser)), 'After a frontend\'s check the page\'s check runs for the server\'s address.');
        $again = $this->checks->beginPasskeyCheck($person);
        $this->assertInstanceOf(Refusal::class, $this->checks->checkPasskey($this->browserSession($person), $again->kept, $serverDevice->answer($again->forBrowser, self::FRONTEND)), 'The page does not take the frontend\'s origin.');

        $this->assertNull(config('passkeys.relying_party_id'), 'The library\'s shared configuration holds no relying party.');
        $this->assertNull(config('passkeys.allowed_origins'), 'Nor any origin.');
    }

    public function test_an_address_kept_on_the_request_that_is_not_an_origin_is_a_fault_and_checks_nothing(): void
    {
        $person = $this->people->withSignIn();
        $this->atFrontend('not an address');

        $this->expectException(\LogicException::class);
        $this->checks->beginPasskeyCheck($person);
    }

    /**
     * Make the request in hand one the first-party step passed, with the frontend's address kept on it.
     *
     * @param  string  $origin  The frontend's address.
     */
    private function atFrontend(string $origin): void
    {
        $request = Request::create($this->serverOrigin().'/api/v1/frontendSignIns/passwords', 'POST');
        $request->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, $origin);
        $this->swap('request', $request);
    }

    /**
     * Make the request in hand one to the server's own pages.
     */
    private function atServer(): void
    {
        $this->swap('request', Request::create($this->serverOrigin().'/signIn/secondFactor'));
    }

    /**
     * Register a passkey for the person from the device, at the request's address.
     *
     * @param  Person  $person  The person.
     * @param  SoftwareAuthenticator  $device  The device, reporting its own origin.
     */
    private function register(Person $person, SoftwareAuthenticator $device): Passkey
    {
        $registration = $this->factors->beginPasskey($person);
        $setUp = $this->factors->registerPasskey($person, 'Key', $registration->kept, $device->register($registration->forBrowser));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);

        return (new Passkey)->newQuery()->where('public_id', $setUp->id->value)->firstOrFail();
    }

    /**
     * The relying party's id that registration options name.
     *
     * @param  array<array-key, mixed>  $options  The options for the browser.
     */
    private function relyingPartyOf(array $options): mixed
    {
        return is_array($options['rp'] ?? null) ? ($options['rp']['id'] ?? null) : null;
    }

    /**
     * The credential ids a list of descriptors names.
     *
     * @param  array<array-key, mixed>|string|int|float|bool|null  $descriptors  The list, as the options
     *                                                                           for the browser hold it.
     * @return list<mixed>
     */
    private function credentialIds(mixed $descriptors): array
    {
        return is_array($descriptors) ? array_values(array_map(static fn (mixed $one): mixed => is_array($one) ? ($one['id'] ?? null) : null, $descriptors)) : [];
    }

    /**
     * The server's own address, as a browser on its pages reports it.
     */
    private function serverOrigin(): string
    {
        return (string) FrontendOrigin::ofAddress((string) config('app.url'))?->text();
    }
}
