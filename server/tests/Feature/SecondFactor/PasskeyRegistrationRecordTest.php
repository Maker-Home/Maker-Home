<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Http\Resources\FrontendAuthenticators\ListedPasskey;
use App\Models\SecondFactor\Passkey;
use App\Support\SecondFactor\FactorSetUp;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * How a passkey was registered, kept on its record (docs/design.md SEC-70, SEC-2, POR-16): a new passkey is
 * asked for a discoverable credential where the authenticator can hold one, with user verification
 * preferred, and the browser is asked to say whether it made one; the record keeps whether the person was
 * verified and what the browser said; and only a passkey registered with user verification and not said to
 * be other than discoverable signs a person in by itself, which its listing says.
 */
final class PasskeyRegistrationRecordTest extends SecondFactorTestCase
{
    public function test_a_new_passkey_is_asked_for_a_discoverable_credential_and_the_browser_to_say_whether_it_made_one(): void
    {
        $registration = $this->factors->beginPasskey($this->people->withSignIn());
        $selection = $registration->forBrowser['authenticatorSelection'] ?? null;
        $this->assertIsArray($selection);

        $this->assertSame('preferred', $selection['residentKey'] ?? null);
        $this->assertSame('preferred', $selection['userVerification'] ?? null);
        $this->assertSame(['credProps' => true], $registration->forBrowser['extensions'] ?? null);
    }

    /**
     * @return array<string, array{0: bool, 1: ?bool, 2: bool}>
     */
    public static function registrations(): array
    {
        return [
            'verified and discoverable' => [true, true, true],
            'verified, the browser saying nothing of discoverable' => [true, null, true],
            'verified and not discoverable' => [true, false, false],
            'not verified' => [false, true, false],
        ];
    }

    #[DataProvider('registrations')]
    public function test_the_record_keeps_how_the_passkey_was_registered_and_says_whether_it_signs_in(bool $verifiesPerson, ?bool $discoverable, bool $signsIn): void
    {
        $person = $this->people->withSignIn();
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $device->verifiesPerson = $verifiesPerson;
        $device->discoverable = $discoverable;
        $registration = $this->factors->beginPasskey($person);

        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Phone', $registration->kept, $device->register($registration->forBrowser)));

        $passkey = (new Passkey)->newQuery()->where('person_id', $person->id)->firstOrFail();
        $this->assertSame($verifiesPerson, $passkey->registered_with_user_verification);
        $this->assertSame($discoverable, $passkey->discoverable);
        $this->assertSame($signsIn, $passkey->signsIn());
        $this->assertSame($signsIn, ListedPasskey::of($passkey, true, $person)->signsIn);
    }
}
