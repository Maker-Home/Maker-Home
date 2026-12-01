<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use Tests\Support\Audit\PersonFieldTrail;
use Tests\Support\SecondFactor\SoftwareAuthenticator;
use Tests\Support\TableText;

/**
 * What a person calls a passkey and an authenticator app is a sensitive field of theirs (docs/design.md
 * AUD-7, AUD-9, SEC-2): its value is kept apart from the entry, read in the trail by whoever may see how
 * the person signs in, and removed with the record's kept-apart values.
 */
final class SecondFactorNamesTrailTest extends SecondFactorTestCase
{
    use PersonFieldTrail;

    public function test_a_passkeys_name_is_kept_apart_read_by_the_sign_in_class_and_removable(): void
    {
        $person = $this->people->withSignIn();
        $name = 'Desk key '.bin2hex(random_bytes(6));
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);

        $setUp = $this->factors->registerPasskey($person, $name, $registration->kept, $device->register($registration->forBrowser));

        $this->assertInstanceOf(FactorSetUp::class, $setUp);
        $this->assertFalse(TableText::anyHolds(['audit_entries'], $name));
        $this->assertPersonFieldsKeptApart('passkey', $setUp->id->value, $person->public_id, ['name' => [$name, VisibilityClass::Private]]);
    }

    public function test_an_authenticator_apps_name_is_kept_apart_read_by_the_sign_in_class_and_removable(): void
    {
        $person = $this->people->withSignIn();
        $name = 'Spare phone '.bin2hex(random_bytes(6));
        $secret = $this->factors->newAuthenticator($person)->secret;

        $setUp = $this->factors->setUpAuthenticator($person, $name, $secret, $this->codes->getCurrentOtp($secret));

        $this->assertNotInstanceOf(Refusal::class, $setUp);
        $this->assertFalse(TableText::anyHolds(['audit_entries'], $name));
        $this->assertPersonFieldsKeptApart('authenticator', $this->factors->authenticatorsOf($person)[0]->public_id, $person->public_id, ['name' => [$name, VisibilityClass::Private]]);
    }
}
