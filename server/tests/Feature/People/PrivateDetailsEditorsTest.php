<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\People\SignInAddressResult;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\Agreements\CreatePersonSignatureRequestRequest;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\People\NewPerson;
use App\Support\Permissions\StartingRoles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;

/**
 * Who edits a person's private details by default (docs/design.md PRM-3, MEM-13, MEM-22, AGE-1): the starting
 * role Employee views them and completes the private details of onboarding, the date of birth asked where
 * no age is on record before an agreement is signed, the ID check, the private photo and the agreement,
 * and is refused an edit of a person's contact details, their legal name, their sign-in address and their guardians; the starting role
 * Membership edits them. A guardian who holds the edit of a date of birth by a role, and is not shown the
 * child's private details, is refused it and the date is kept.
 */
final class PrivateDetailsEditorsTest extends PersonProfileTestCase
{
    public function test_an_employee_completes_the_private_details_of_onboarding_and_is_refused_every_other_edit_of_private_details(): void
    {
        $person = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Newcomer '.bin2hex(random_bytes(4))));
        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($person, 'newcomer-'.bin2hex(random_bytes(4)).'@example.org'));
        $as = $this->holding('Employee');
        $path = '/api/v1/people/'.$person->public_id;
        $agreement = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Membership agreement', 'The agreement text.', false, null));

        $this->sign($person, $agreement, $as)->assertStatus(422)->assertJsonPath('error.code', 'ageNeeded')
            ->assertJsonPath('error.message', "Say whether {$person->display_name} is 18 or older, or under 18, first.");
        $this->callOperation('PUT', $path.'/dateOfBirth', ['dateOfBirth' => CarbonImmutable::now()->subYears(30)->format('Y-m-d')], $this->withTagOf($path, $as))->assertStatus(200)
            ->assertJsonPath('under18', false);
        $this->callOperationFromRead('POST', $path.'/identityChecks', ['documentType' => 'passport'], [...$as, 'Idempotency-Key' => 'id-'.$this->unknownId()->value])->assertStatus(201);
        $this->callOperationWithBody('PUT', $path.'/privatePhoto', self::png(4, 4), 'image/png', $this->withTagOf($path, $as))->assertStatus(200)
            ->assertJsonPath('privatePhoto.takenAt', fn (mixed $at): bool => is_string($at));
        $this->sign($person, $agreement, $as)->assertStatus(201)->assertJsonPath('stillToSign', ['person']);
        $this->callOperation('POST', '/api/v1/people', ['legalName' => 'Made At The Desk', 'displayName' => 'Desk'], $as)->assertStatus(201);

        $other = $this->people->person();
        $refused = [
            'contact details' => fn (): mixed => $this->callOperation('PATCH', $path, ['phone' => '+1 555 020 0001'], $this->withTagOf($path, $as)),
            'the legal name' => fn (): mixed => $this->callOperation('PUT', $path.'/legalName', ['legalName' => 'A New Name', 'reason' => 'Changed.'], $this->withTagOf($path, $as)),
            'the sign-in address' => fn (): mixed => $this->callOperation('POST', $path.'/changeSignInAddress', ['newAddress' => 'new-'.bin2hex(random_bytes(4)).'@example.org', 'idTypeSeen' => 'Passport'], [...$as, 'Idempotency-Key' => 'address-'.$this->unknownId()->value]),
            'a guardian added' => fn (): mixed => $this->callOperation('POST', $path.'/guardians', ['guardianPersonId' => $other->public_id], $as),
            'a guardian removed' => fn (): mixed => $this->callOperation('DELETE', $path.'/guardians/'.$other->public_id, null, $as),
        ];
        foreach ($refused as $what => $call) {
            $call()->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
    }

    public function test_a_membership_admin_edits_a_persons_contact_details(): void
    {
        $person = $this->people->withSignIn();
        $as = $this->holding(StartingRoles::MEMBERSHIP);
        $path = '/api/v1/people/'.$person->public_id;

        $this->callOperation('PATCH', $path, ['phone' => '+1 555 020 0002'], $this->withTagOf($path, $as))->assertStatus(200)
            ->assertJsonPath('phone', '+1 555 020 0002');
    }

    public function test_a_guardian_who_holds_the_edit_of_a_date_of_birth_but_is_not_shown_it_is_refused_and_the_date_kept(): void
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        [, $as] = $this->signedIn([Permission::MembersDateOfBirthEdit], person: $guardian);
        $path = '/api/v1/people/'.$child->public_id;
        $born = $child->date_of_birth;

        $this->callOperation('PUT', $path.'/dateOfBirth', ['dateOfBirth' => '1980-02-03'], $this->withTagOf($path, $as))->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['dateOfBirth']]]);
        $this->assertSame($born, $this->stored(Person::class)->whereKey($child->id)->sole()->date_of_birth);
    }

    /**
     * Press Show code to sign for a person at onboarding.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function sign(Person $person, Document $agreement, array $as): mixed
    {
        $response = $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/signatureRequests', ['documentId' => $agreement->public_id, 'delivery' => 'code'], [...$as, 'Idempotency-Key' => 'sign-'.$this->unknownId()->value]);
        $this->app->forgetInstance(CreatePersonSignatureRequestRequest::class);

        return $response;
    }

    /**
     * The headers of a new person signed in who holds a starting role, with a second factor just proven.
     *
     * @param  string  $name  The starting role's name.
     * @return array<string, string>
     */
    private function holding(string $name): array
    {
        $made = $this->callers->signedIn();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf($name))->sole();
        $this->assertInstanceOf(Person::class, $made['person']);
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($made['person'], $role, null, ActedBy::system()));
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }
}
