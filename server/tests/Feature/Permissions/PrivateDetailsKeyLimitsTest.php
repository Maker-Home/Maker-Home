<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * A legal name an ID check accepted is locked against the general change of a person for an integration key
 * too (docs/design.md MEM-18, PRM-7): a key given every permission a role can be given changes neither another
 * person's locked legal name nor its maker's through it.
 */
final class PrivateDetailsKeyLimitsTest extends RegistrationsTestCase
{
    public function test_a_key_given_every_permission_changes_no_locked_legal_name_by_the_general_change(): void
    {
        $maker = $this->maker();
        $key = $this->keyOf($maker);
        $other = $this->people->person();
        $this->checked($other);
        $this->checked($maker);

        foreach (['another person' => $other, 'its maker' => $maker] as $whose => $person) {
            $before = $this->fresh($person)->legal_name;
            $path = '/api/v1/people/'.$person->public_id;
            $this->callOperation('PATCH', $path, ['legalName' => 'Not By A Key'], $this->withTagOf($path, $key))
                ->assertStatus(422)->assertJsonPath('error.code', 'legalNameLocked');
            $this->assertSame($before, $this->fresh($person)->legal_name, $whose);
        }
    }

    /**
     * A person signed in with a second factor just proven, who holds every permission a role can be given: a
     * key's maker.
     */
    private function maker(): Person
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $this->grantRoleWithPermissions($made['person'], self::everyPermissionARoleCanBeGranted());

        return $made['person'];
    }

    /**
     * The header of an integration key a person makes, given every permission a role can be given.
     *
     * @param  Person  $maker  Who makes it, holding those permissions.
     * @return array<string, string>
     */
    private function keyOf(Person $maker): array
    {
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), self::everyPermissionARoleCanBeGranted(), null, null, $maker->publicId()));

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * Record an ID check of a person, which locks their legal name.
     *
     * @param  Person  $person  The person checked.
     */
    private function checked(Person $person): void
    {
        $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::DrivingLicense, ActedBy::person($this->people->person()));
    }

    /**
     * A person as stored now.
     *
     * @param  Person  $person  The person.
     */
    private function fresh(Person $person): Person
    {
        return $this->stored(Person::class)->whereKey($person->id)->sole();
    }
}
