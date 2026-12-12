<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\SignIn\SignInFactor;
use Tests\Support\Audit\PersonFieldTrail;
use Tests\Support\TableText;

/**
 * A personal token's name, and the device and network address a session was made from, are sensitive
 * fields of the person signed in (docs/design.md AUD-7, AUD-9, R159, SEC-21): each value is kept apart
 * from the entry and removed with the record's kept-apart values. The name and the device are read in
 * the trail by whoever may see how the person signs in; the address is in no answer, and nobody reads it.
 */
final class SignInSessionTrailTest extends SignInTestCase
{
    use PersonFieldTrail;

    public function test_a_browsers_device_and_address_are_kept_apart_and_the_device_is_read_by_the_sign_in_class(): void
    {
        $person = $this->people->withSignIn();
        $device = 'Firefox on a laptop '.bin2hex(random_bytes(6));
        $address = '198.51.100.'.random_int(1, 254);

        $session = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::Password, $device, $address);

        $this->assertFalse(TableText::anyHolds(['audit_entries'], $device));
        $this->assertPersonFieldsKeptApart('signInSession', $session->public_id, $person->public_id, [
            'device' => [$device, VisibilityClass::Private],
            'madeFromAddress' => [$address, null],
        ]);
    }

    public function test_a_personal_tokens_name_is_kept_apart_and_read_by_the_sign_in_class(): void
    {
        $made = $this->callers->withPersonalToken();
        $session = $made['session'];
        $name = (string) $session->name;

        $this->assertNotSame('', $name);
        $this->assertFalse(TableText::anyHolds(['audit_entries'], $name));
        $this->assertPersonFieldsKeptApart('signInSession', $session->public_id, $made['person']->public_id, [
            'name' => [$name, VisibilityClass::Private],
            'device' => [$session->device, VisibilityClass::Private],
            'madeFromAddress' => [(string) $session->made_from_address, null],
        ]);
    }
}
