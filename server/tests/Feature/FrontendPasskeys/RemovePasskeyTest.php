<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendPasskeys;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Reauthentication;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Removing a passkey through a first-party frontend (docs/design.md SEC-2, SEC-59, R274): one of any
 * address, one that works only elsewhere included, with a reauthentication each time; the last factor takes
 * the recovery codes with it; and another person's passkey is refused under their path and not found under the caller's.
 */
final class RemovePasskeyTest extends FrontendPasskeysTestCase
{
    public function test_a_passkey_of_another_address_is_removed_here_and_the_last_factor_takes_the_codes_with_it(): void
    {
        $browser = $this->signedInBrowser(secondFactor: false);
        $elsewhere = $this->serverPasskey($browser['person']);
        $registered = $this->registerThrough($browser, new SoftwareAuthenticator($this->frontend->origin));
        $here = (string) $registered->json('passkey.id');

        $this->callOperation('DELETE', $this->passkeysPath($browser['person'], $elsewhere->public_id), headers: $browser['headers'])->assertStatus(204);
        $this->assertSame([$here], array_map(static fn (object $key): string => (string) $key->public_id, $this->factors->passkeysOf($browser['person'])));
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($browser['person']), 'A factor is left, and its codes.');
        $this->assertContains([Reauthentication::Each, 'removePasskey', [$browser['person']->public_id, $elsewhere->public_id]], $this->reauthentications->asked);

        $this->callOperation('DELETE', $this->passkeysPath($browser['person'], $here), headers: $browser['headers'])->assertStatus(204);

        $this->assertFalse($this->factors->isSetUp($browser['person']));
        $this->assertSame(0, $this->factors->unusedRecoveryCodes($browser['person']), 'The codes go with the last factor.');
        $this->assertCount(2, $this->announced(HookName::SecondFactorRemoved));
    }

    public function test_a_passkey_removed_once_is_not_found_the_second_time(): void
    {
        $browser = $this->signedInBrowser();
        $passkey = $this->serverPasskey($browser['person']);

        $this->callOperation('DELETE', $this->passkeysPath($browser['person'], $passkey->public_id), headers: $browser['headers'])->assertStatus(204);
        $this->callOperation('DELETE', $this->passkeysPath($browser['person'], $passkey->public_id), headers: $browser['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertCount(1, $this->announced(HookName::SecondFactorRemoved));
    }

    public function test_another_persons_passkey_is_refused_by_their_id_and_not_found_by_the_callers(): void
    {
        $browser = $this->signedInBrowser();
        $other = $this->people->withSignIn();
        $theirs = $this->serverPasskey($other);

        $this->callOperation('DELETE', $this->passkeysPath($other, $theirs->public_id), headers: $browser['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', $this->passkeysPath($browser['person'], $theirs->public_id), headers: $browser['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertCount(1, $this->factors->passkeysOf($other));
    }

    public function test_without_a_reauthentication_nothing_is_removed(): void
    {
        $browser = $this->signedInBrowser();
        $passkey = $this->serverPasskey($browser['person']);
        $this->reauthentications->given = false;

        $this->callOperation('DELETE', $this->passkeysPath($browser['person'], $passkey->public_id), headers: $browser['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertCount(1, $this->factors->passkeysOf($browser['person']));
    }

    public function test_a_field_it_does_not_take_is_refused(): void
    {
        $browser = $this->signedInBrowser();
        $passkey = $this->serverPasskey($browser['person']);

        $this->callOperation('DELETE', $this->passkeysPath($browser['person'], $passkey->public_id), ['confirm' => true], $browser['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.confirm', 'The operation takes no such field.');

        $this->assertCount(1, $this->factors->passkeysOf($browser['person']));
    }
}
