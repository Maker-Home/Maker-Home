<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendPasskeys;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Beginning a passkey's set-up through a first-party frontend (docs/design.md SEC-2, SEC-59, R274,
 * API-13): the options are made for the frontend's own address and leave out the person's passkeys
 * there, a reauthentication is asked each time, and the person the path names is the caller alone.
 */
final class BeginPasskeySetUpTest extends FrontendPasskeysTestCase
{
    public function test_the_options_are_for_the_frontends_address_and_leave_out_only_its_own_passkeys(): void
    {
        $browser = $this->signedInBrowser();
        $this->serverPasskey($browser['person']);
        $device = new SoftwareAuthenticator($this->frontend->origin);
        $this->registerThrough($browser, $device)->assertStatus(201);

        $begun = $this->beginSetUp($browser);

        $options = $this->optionsOf($begun);
        $rp = $options['rp'] ?? null;
        $this->assertIsArray($rp);
        $this->assertSame((string) parse_url($this->frontend->origin, PHP_URL_HOST), $rp['id'] ?? null, 'The relying party is the frontend\'s host.');
        $excluded = array_map(static fn (mixed $credential): mixed => is_array($credential) ? ($credential['id'] ?? null) : null, (array) ($options['excludeCredentials'] ?? []));
        $this->assertSame([$device->credentialId()], $excluded, 'Only the passkey of this address is left out.');
        $this->assertSame('no-store', $begun->headers->get('Cache-Control'));
        $this->assertContains([Reauthentication::Each, 'beginPasskeySetUp', [$browser['person']->public_id]], $this->reauthentications->asked, 'A reauthentication is asked each time.');
    }

    public function test_without_a_reauthentication_nothing_is_begun(): void
    {
        $browser = $this->signedInBrowser();
        $this->reauthentications->given = false;

        $this->beginSetUp($browser)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->reauthentications->given = true;
        $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => '{}'], $browser['headers'])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_another_persons_id_is_refused(): void
    {
        $browser = $this->signedInBrowser();
        $other = $this->people->withSignIn();

        $this->callOperation('POST', $this->setUpsPath($other), headers: $browser['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_field_it_does_not_take_is_refused(): void
    {
        $browser = $this->signedInBrowser();

        $this->callOperation('POST', $this->setUpsPath($browser['person']), ['name' => 'Laptop'], $browser['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.name', 'The operation takes no such field.');
    }

    public function test_a_key_without_the_mark_is_refused_before_anything_is_begun(): void
    {
        $browser = $this->signedInBrowser();

        $this->callOperation('POST', $this->setUpsPath($browser['person']), headers: [...$browser['headers'], 'MH-Integration-Key' => 'mhk_notAKeyOnFile'])
            ->assertStatus(401);
        $withoutKey = $browser['headers'];
        unset($withoutKey['MH-Integration-Key']);
        $this->callOperation('POST', $this->setUpsPath($browser['person']), headers: $withoutKey)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemSignInPass->value);
        $this->assertSame([], $this->reauthentications->asked, 'No reauthentication was asked.');
    }

    public function test_a_browser_not_signed_in_to_the_tokens_session_is_refused(): void
    {
        $browser = $this->signedInBrowser();
        $elsewhere = $this->frontends->handle($this->frontend);

        $this->callOperation('POST', $this->setUpsPath($browser['person']), headers: $this->frontend->headers($elsewhere, ['Authorization' => $browser['headers']['Authorization']]))
            ->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
    }
}
