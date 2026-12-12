<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendPasskeys;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInFactor;
use App\Models\SecondFactor\Passkey;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\SecondFactor\PasskeyAddress;
use Illuminate\Http\Request;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Registering a passkey through a first-party frontend (docs/design.md SEC-2, SEC-59, R274, API-13): the
 * set-up waiting in the browser, begun with a reauthentication, is the gate; the passkey belongs to the
 * frontend's address and works only there; the person's new recovery codes are answered once; and a
 * registration with no set-up waiting, a second press among them, stores nothing.
 */
final class RegisterPasskeyTest extends FrontendPasskeysTestCase
{
    public function test_a_passkey_registered_belongs_to_the_frontends_address_and_comes_with_new_recovery_codes(): void
    {
        $browser = $this->signedInBrowser();
        $device = new SoftwareAuthenticator($this->frontend->origin);

        $registered = $this->registerThrough($browser, $device, '  Laptop ');

        $registered->assertStatus(201)->assertJsonPath('passkey.name', 'Laptop')->assertJsonPath('passkey.origin', $this->frontend->origin)->assertJsonPath('passkey.worksHere', true);
        $this->assertSame('no-store', $registered->headers->get('Cache-Control'));
        $passkey = (new Passkey)->newQuery()->where('public_id', $registered->json('passkey.id'))->firstOrFail();
        $this->assertSame($browser['person']->id, $passkey->person_id);
        $this->assertSame($device->credentialId(), $passkey->credential_id);
        $this->assertSame($this->frontend->origin, $passkey->origin);
        $codes = $registered->json('recoveryCodes');
        $this->assertIsArray($codes);
        $this->assertCount(10, $codes);
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($browser['person']), 'The codes answered are the person\'s set.');
        $this->assertSame(['personId' => $browser['person']->public_id, 'factor' => 'passkeyOrSecurityKey'], array_last($this->announced(HookName::SecondFactorSetUp)));
        $this->assertNotNull($this->stored($browser['session'])->provenAt(SignInFactor::PasskeyOrSecurityKey), 'The passkey counts as proven in the browser\'s sign-in session.');

        $here = $this->app->make(SecondFactorChecks::class);
        $this->atFrontend();
        $challenge = $here->beginPasskeyCheck($browser['person']);
        $this->assertTrue($here->checkPasskey($browser['person'], $challenge->kept, $device->answer($challenge->forBrowser)), 'It answers at the frontend\'s address.');
        $this->swap('request', Request::create('/'));
        $this->assertSame([], array_map(static fn (Passkey $key): string => $key->public_id, $this->factors->passkeysHere($browser['person'])), 'It is not offered at the server\'s address.');
    }

    public function test_a_registration_pressed_twice_stores_one_passkey_and_the_second_is_not_found(): void
    {
        $browser = $this->signedInBrowser();
        $device = new SoftwareAuthenticator($this->frontend->origin);
        $options = $this->optionsOf($this->beginSetUp($browser));
        $body = ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => $device->register($options)];

        $this->callOperation('POST', $this->passkeysPath($browser['person']), $body, $browser['headers'])->assertStatus(201);
        $this->callOperation('POST', $this->passkeysPath($browser['person']), $body, $browser['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertCount(1, $this->factors->passkeysOf($browser['person']));
    }

    public function test_an_answer_from_a_tab_whose_set_up_was_replaced_leaves_the_newer_set_up_waiting(): void
    {
        $browser = $this->signedInBrowser();
        $device = new SoftwareAuthenticator($this->frontend->origin);
        $older = $this->beginSetUp($browser);
        $newer = $this->beginSetUp($browser);

        $stale = $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $older->json('setUpId'), 'name' => 'Old tab', 'answer' => $device->register($this->optionsOf($older))], $browser['headers']);
        $current = $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $newer->json('setUpId'), 'name' => 'New tab', 'answer' => $device->register($this->optionsOf($newer))], $browser['headers']);

        $this->assertNotSame($older->json('setUpId'), $newer->json('setUpId'));
        $stale->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $current->assertStatus(201)->assertJsonPath('passkey.name', 'New tab');
        $this->assertCount(1, $this->factors->passkeysOf($browser['person']));
    }

    public function test_with_no_set_up_waiting_in_this_browser_nothing_is_stored(): void
    {
        $browser = $this->signedInBrowser();
        $other = $this->frontends->signedInHandle($this->frontend, $browser['session']);
        $options = $this->optionsOf($this->beginSetUp($browser));

        $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => (new SoftwareAuthenticator($this->frontend->origin))->register($options)], $this->frontend->headers($other, ['Authorization' => $browser['headers']['Authorization']]))
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame([], $this->factors->passkeysOf($browser['person']), 'A set-up waits in the browser that began it, and in no other.');
    }

    public function test_an_answer_that_does_not_verify_stores_nothing_and_the_set_up_is_begun_again(): void
    {
        $browser = $this->signedInBrowser();
        $options = $this->optionsOf($this->beginSetUp($browser));
        $elsewhere = new SoftwareAuthenticator('https://another.example.org');

        $refused = $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => $elsewhere->register($options)], $browser['headers']);
        $broken = $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => '{"type":"public-key"}'], $browser['headers']);

        $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['passkey']]]);
        $broken->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['passkey']]]);
        $this->assertSame([], $this->factors->passkeysOf($browser['person']));
        $this->registerThrough($browser, new SoftwareAuthenticator($this->frontend->origin))->assertStatus(201);
    }

    public function test_an_empty_name_is_refused_and_keeps_the_options_for_the_next_try(): void
    {
        $browser = $this->signedInBrowser();
        $device = new SoftwareAuthenticator($this->frontend->origin);
        $options = $this->optionsOf($this->beginSetUp($browser));
        $answer = $device->register($options);

        $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => '   ', 'answer' => $answer], $browser['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => $answer], $browser['headers'])->assertStatus(201);
    }

    public function test_a_set_up_begun_on_the_password_alone_is_not_registered_once_the_person_has_a_second_factor(): void
    {
        $browser = $this->signedInBrowser(secondFactor: false);
        $this->assertFalse($this->factors->isSetUp($browser['person']));
        $options = $this->optionsOf($this->beginSetUp($browser));
        $this->serverPasskey($browser['person']);

        $late = $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => (new SoftwareAuthenticator($this->frontend->origin))->register($options)], $browser['headers']);

        $late->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertCount(1, $this->factors->passkeysOf($browser['person']), 'Only the factor set up meanwhile is on file.');
    }

    public function test_a_person_with_no_second_factor_registers_their_first_one(): void
    {
        $browser = $this->signedInBrowser(secondFactor: false);

        $this->registerThrough($browser, new SoftwareAuthenticator($this->frontend->origin))->assertStatus(201);

        $this->assertTrue($this->factors->isSetUp($browser['person']));
    }

    public function test_another_persons_id_is_refused(): void
    {
        $browser = $this->signedInBrowser();
        $other = $this->people->withSignIn();
        $this->optionsOf($this->beginSetUp($browser));

        $this->callOperation('POST', $this->passkeysPath($other), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => '{}'], $browser['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame([], $this->factors->passkeysOf($other));
    }

    public function test_a_field_it_does_not_take_is_refused(): void
    {
        $browser = $this->signedInBrowser();

        $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => '{}', 'setUp' => 'x'], $browser['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['setUp']]]);
    }

    public function test_no_reauthentication_is_asked(): void
    {
        $browser = $this->signedInBrowser();
        $options = $this->optionsOf($this->beginSetUp($browser));
        $this->reauthentications->given = false;

        $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => (new SoftwareAuthenticator($this->frontend->origin))->register($options)], $browser['headers'])
            ->assertStatus(201);
    }

    /**
     * Make the request in hand one the first-party step passed for this test's frontend.
     */
    private function atFrontend(): void
    {
        $request = Request::create('/');
        $request->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, $this->frontend->origin);
        $this->swap('request', $request);
        $this->assertSame(FirstPartyCall::ORIGIN_ATTRIBUTE, PasskeyAddress::FIRST_PARTY_ORIGIN);
    }
}
