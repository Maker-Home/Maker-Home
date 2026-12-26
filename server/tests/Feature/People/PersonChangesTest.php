<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\Authorizer;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingKeyVerifier;
use Tests\Support\Database\CountsStatements;
use Tests\Support\People\ChargedPeople;
use Tests\Support\Permissions\FixedKeyPermissions;

/**
 * The operations that make and change a person's record: createPerson, changePerson, with the date of birth,
 * setPersonLegalName and listPossibleDuplicates, with what the import source brings read-only while it is in
 * charge (MEM-1, MEM-13, MEM-14, AGE-1, PRM-15, MIG-25).
 */
final class PersonChangesTest extends PeopleOperationsTestCase
{
    use CountsStatements;

    public function test_create_person_makes_a_record_with_no_sign_in_and_warns_of_whom_it_looks_like(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $existing = $this->person();
        $body = ['legalName' => $existing->display_name, 'dateOfBirth' => $existing->date_of_birth, 'email' => null, 'phone' => '+1 555 010 0000',
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sample City', 'region' => 'Sample Region', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+1 555 010 0001']];

        $response = $this->callOperation('POST', '/api/v1/people', $body, $as)->assertStatus(201);

        $this->assertSame([['id' => $existing->public_id, 'name' => $existing->display_name]], ApiTestCase::withoutTags($response->json('possibleDuplicates')));
        $this->assertSame([$existing->display_name, $existing->display_name], [$response->json('person.displayName'), $response->json('person.legalName')], 'A display name left out is a copy of the legal name.');
        $this->assertNull($response->json('person.signInAddress'));
        $this->assertSame(['name' => 'Sample Contact', 'phone' => '+1 555 010 0001'], ApiTestCase::withoutTags($response->json('person.emergencyContact')));
        $this->assertSame('1 Sample Street', $this->stored(Person::class)->where('public_id', $response->json('person.id'))->value('postal_line_1'));
        $this->assertCount(1, array_filter($this->announced(HookName::PersonCreated), static fn (array $about): bool => $about['personId'] === $response->json('person.id')));
    }

    public function test_create_person_takes_the_age_saved_the_gravatar_switch_and_the_note_and_refuses_an_age_beside_a_date_of_birth(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $legal = 'Sample Aged '.$this->ids->next()->value;

        $made = $this->callOperation('POST', '/api/v1/people', ['legalName' => $legal, 'statedAge' => 'adult', 'useGravatar' => false, 'note' => 'Prefers texts.'], $as)->assertStatus(201)
            ->assertJsonPath('person.statedAge', 'adult')->assertJsonPath('person.useGravatar', false);
        $this->callOperation('GET', '/api/v1/people/'.$made->json('person.id').'/note', headers: $as)->assertStatus(200)->assertJsonPath('text', 'Prefers texts.');

        $refused = $legal.' again';
        $this->callOperation('POST', '/api/v1/people', ['legalName' => $refused, 'statedAge' => 'adult', 'dateOfBirth' => $this->fixture->bornYearsAgo(31)->format('Y-m-d')], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'dateOfBirthOnRecord');
        $this->assertSame(0, DB::table('people')->where('legal_name', $refused)->count(), 'Nothing is made where it refuses.');
    }

    public function test_create_person_refuses_a_note_or_an_age_from_a_caller_who_may_not_set_it_and_makes_nothing(): void
    {
        foreach ([[Permission::MembersPersonNoteEdit, ['note' => 'Prefers texts.']], [Permission::MembersDateOfBirthEdit, ['statedAge' => 'adult']]] as [$lacking, $field]) {
            $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members], [$lacking])));
            $legal = 'Sample Refused '.$this->ids->next()->value;

            $this->callOperation('POST', '/api/v1/people', ['legalName' => $legal, ...$field], $as)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $lacking->value);
            $this->assertSame(0, DB::table('people')->where('legal_name', $legal)->count(), 'Nothing is made without '.$lacking->value.'.');
        }
    }

    public function test_a_page_of_four_possible_duplicates_costs_the_statements_of_one(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $body = ['legalName' => 'Sample Twin '.$this->ids->next()->value, 'dateOfBirth' => $this->fixture->bornYearsAgo(31)->format('Y-m-d')];
        $made = fn (): string => (string) $this->callOperation('POST', '/api/v1/people', $body, $as)->assertStatus(201)->json('person.id');
        $person = $made();
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/people/'.$person.'/possibleDuplicates', headers: $as)->assertStatus(200);
        $made();
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (range(1, 3) as $more) {
            $made();
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four people alike, each a person of their own, cost what one does.');
    }

    public function test_create_person_keeps_a_display_name_given_beside_the_legal_name_and_refuses_a_name_of_two_lines(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $legal = 'Sample Legal '.$this->ids->next()->value;

        $born = $this->fixture->bornYearsAgo(31)->format('Y-m-d');
        $made = $this->callOperation('POST', '/api/v1/people', ['legalName' => $legal, 'displayName' => 'Sam', 'dateOfBirth' => $born], $as)->assertStatus(201);
        $this->assertSame(['Sam', $legal], [$made->json('person.displayName'), $made->json('person.legalName')]);
        $alike = $this->callOperation('POST', '/api/v1/people', ['legalName' => $legal, 'dateOfBirth' => $born], $as)->assertStatus(201);
        $this->assertSame([['id' => $made->json('person.id'), 'name' => 'Sam']], ApiTestCase::withoutTags($alike->json('possibleDuplicates')), 'A summary of a person names them by their display name.');
        $this->callOperation('POST', '/api/v1/people', ['legalName' => "Two\nLines"], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['legalName']]]);
        $this->callOperation('POST', '/api/v1/people', ['displayName' => 'Only Shown'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['legalName']]]);
    }

    public function test_a_name_is_one_line_of_something_besides_spaces_and_is_kept_without_the_spaces_at_its_ends(): void
    {
        $person = $this->person();
        $as = $this->signedIn($person);
        $path = '/api/v1/people/'.$person->public_id;

        foreach (['legalName', 'displayName'] as $field) {
            foreach (['a line feed at the end' => "Ends In A Line\n", 'spaces alone' => '   ', 'a tab' => "Has\tTab", 'a null byte' => "Has\0Null"] as $case => $name) {
                $this->callOperation('PATCH', $path, [$field => $name], $this->withTagOf($path, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => [$field]]]);
                $this->assertNotSame($name, $this->fresh($person)->{$field === 'legalName' ? 'legal_name' : 'display_name'}, "A {$field} with {$case} is refused.");
            }
        }
        $this->callOperation('PATCH', $path, ['legalName' => '  Trimmed Legal  ', 'displayName' => ' Trimmed Shown '], $this->withTagOf($path, $as))->assertStatus(200)
            ->assertJsonPath('legalName', 'Trimmed Legal')->assertJsonPath('displayName', 'Trimmed Shown');
        $made = $this->callOperation('POST', '/api/v1/people', ['legalName' => ' Made Trimmed '], $this->signedIn($this->staff(self::everyPermissionOf([Area::Members]))))->assertStatus(201);
        $this->assertSame(['Made Trimmed', 'Made Trimmed'], [$made->json('person.legalName'), $made->json('person.displayName')]);
    }

    public function test_a_key_that_may_create_and_not_view_is_refused_and_makes_no_record(): void
    {
        $keyId = $this->ids->next();
        $token = $this->ids->next()->value;
        $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
        $this->swap(KeyPermissions::class, new FixedKeyPermissions([$keyId->value => [Permission::MembersPersonCreate]]));
        $this->swap(IntegrationKeyVerifier::class, new RecordingKeyVerifier);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->app->forgetInstance(Authorizer::class);
        $name = 'Sample Keyed '.$this->ids->next()->value;

        $this->callOperation('POST', '/api/v1/people', ['legalName' => $name], ['Authorization' => 'Bearer '.$token])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertFalse($this->stored(Person::class)->where('display_name', $name)->exists(), 'The answer holds a record the key may not be given, so the write behind it is rolled back.');
    }

    public function test_a_refusal_of_a_postal_address_names_each_field_in_words_and_never_by_its_path(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));

        $fields = $this->callOperation('POST', '/api/v1/people', ['legalName' => 'Sample', 'postalAddress' => ['lines' => [str_repeat('x', 201)], 'city' => 'Sample City']], $as)->assertStatus(400)->json('error.fields');

        $this->assertIsArray($fields);
        $this->assertSame('The postal address line 1 field must not be greater than 200 characters.', $fields['postalAddress.lines.0'] ?? null);
        $this->assertSame('The postal address region field is required when postal address is present.', $fields['postalAddress.region'] ?? null);
    }

    public function test_create_person_refuses_an_undeclared_field_a_bad_shape_and_a_member(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $member = $this->signedIn($this->person());
        $before = DB::table('people')->count();

        $this->callOperation('POST', '/api/v1/people', ['legalName' => 'Sample', 'colour' => 'red'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);
        $this->callOperation('POST', '/api/v1/people', ['legalName' => 'Sample', 'postalAddress' => ['lines' => []]], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['postalAddress.city']]]);
        $this->callOperation('POST', '/api/v1/people', ['legalName' => 'Sample', 'dateOfBirth' => $this->fixture->bornYearsAgo(30)->format('m/d/Y')], $as)->assertStatus(400);
        $this->callOperation('POST', '/api/v1/people', ['legalName' => 'Sample'], $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame($before, DB::table('people')->count());
    }

    public function test_a_person_changes_their_own_details_and_only_those_sent(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->personWithEveryDetail());
        $as = $this->signedInWithPersonalToken($person);

        $response = $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['phone' => '+1 555 020 0000', 'emergencyContact' => null], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $named = $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['displayName' => 'Shown Own', 'legalName' => 'Legal Own'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);

        $this->assertSame(['Shown Own', 'Legal Own'], [$named->json('displayName'), $named->json('legalName')], 'A person changes both their names.');
        $this->assertSame('+1 555 020 0000', $response->json('phone'));
        $this->assertNull($response->json('emergencyContact'));
        $this->assertSame($person->postal_line_1, $response->json('postalAddress.lines.0'));
        $this->assertNull($this->fresh($person)->emergency_contact_name);
    }

    public function test_a_guardian_keeps_a_child_s_details_up_to_date_and_nobody_else_reaches_them(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $otherGuardian] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $stranger = $this->person();
        $body = ['phone' => '+1 555 030 0000', 'displayName' => 'Kit', 'legalName' => 'Kit Legal'];

        $this->callOperation('PATCH', '/api/v1/people/'.$minor->public_id, $body, $this->withTagOf('/api/v1/people/'.$minor->public_id, $this->signedIn($payer)))->assertStatus(200)->assertJsonPath('phone', '+1 555 030 0000')
            ->assertJsonPath('displayName', 'Kit')->assertJsonPath('legalName', 'Kit Legal');
        $missing = $this->callOperation('PATCH', '/api/v1/people/'.$this->unknownId(), $body, $this->signedIn($stranger))->assertStatus(403);
        foreach (['another adult of the household' => [$adult, $minor], 'the payer, for another adult' => [$payer, $adult], 'a guardian of another' => [$otherGuardian, $minor], 'a stranger' => [$stranger, $payer]] as $case => [$caller, $subject]) {
            $other = $this->callOperation('PATCH', '/api/v1/people/'.$subject->public_id, $body, $this->withTagOf('/api/v1/people/'.$subject->public_id, $this->signedIn($caller)))->assertStatus(403);
            $this->assertSame($missing->json(), $other->json(), "For {$case}, another person's record answers as one that does not exist.");
        }
        $this->callOperation('PATCH', '/api/v1/people/'.$adult->public_id, $body, $this->withTagOf('/api/v1/people/'.$adult->public_id, $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])))))->assertStatus(200);
        $this->assertSame([$payer->display_name, $payer->legal_name], [$this->fresh($payer)->display_name, $this->fresh($payer)->legal_name], 'Nobody refused changed a name.');
    }

    public function test_another_person_s_legal_name_is_changed_only_by_a_holder_of_the_permission_to_correct_it(): void
    {
        $subject = $this->person();
        $path = '/api/v1/people/'.$subject->public_id;
        $updates = $this->ids->next();
        $corrects = $this->ids->next();
        $this->swap(KeyPermissions::class, new FixedKeyPermissions([
            $updates->value => [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPersonEdit],
            $corrects->value => [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPersonEdit, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit],
        ]));
        $this->swap(IntegrationKeyVerifier::class, new RecordingKeyVerifier);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->app->forgetInstance(Authorizer::class);
        $as = function (PublicId $keyId): array {
            $token = $this->ids->next()->value;
            $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));

            return ['Authorization' => 'Bearer '.$token];
        };

        $refused = $this->callOperation('PATCH', $path, ['legalName' => 'Not Allowed', 'displayName' => 'Not Either'], $this->withTagOf($path, $as($updates)))->assertStatus(403);
        $this->assertSame(['permissionMissing', 'members.legalName.edit'], [$refused->json('error.code'), $refused->json('error.permission')]);
        $this->assertSame([$subject->display_name, $subject->legal_name], [$this->fresh($subject)->display_name, $this->fresh($subject)->legal_name], 'Nothing sent beside it changed.');
        $this->callOperation('PATCH', $path, ['displayName' => 'Shown By Key'], $this->withTagOf($path, $as($updates)))->assertStatus(200)->assertJsonPath('displayName', 'Shown By Key');
        $this->callOperation('PATCH', $path, ['legalName' => 'Corrected Legal'], $this->withTagOf($path, $as($corrects)))->assertStatus(200)->assertJsonPath('legalName', 'Corrected Legal');
        $this->callOperation('PATCH', $path, ['legalName' => 'Corrected Again'], $this->withTagOf($path, $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])))))->assertStatus(200)->assertJsonPath('legalName', 'Corrected Again');
    }

    public function test_update_person_details_refuses_an_empty_change_an_undeclared_field_and_a_change_while_the_import_is_in_charge(): void
    {
        $person = $this->person();
        $this->swap(ContactDetailsOwnership::class, new ChargedPeople([$person->id]));
        $as = $this->signedIn($person);

        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, [], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['name' => 'Someone Else'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['phone' => '+1 555 040 0000'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['legalName' => 'Someone Legal'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['displayName' => 'Shown Anyway'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('displayName', 'Shown Anyway');

        $this->assertNull($this->fresh($person)->emergency_contact_phone);
        $this->assertSame([$person->legal_name, 'Shown Anyway'], [$this->fresh($person)->legal_name, $this->fresh($person)->display_name], 'The import holds the legal name alone; the display name is the person\'s.');
    }

    public function test_while_the_import_is_in_charge_the_postal_address_and_the_emergency_contact_are_still_entered(): void
    {
        $person = $this->person();
        $this->swap(ContactDetailsOwnership::class, new ChargedPeople([$person->id]));
        $as = $this->signedIn($person);
        $address = ['lines' => ['2 Sample Street'], 'city' => 'Sample City', 'region' => 'Sample Region', 'postalCode' => '00000', 'country' => 'US'];

        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['postalAddress' => $address, 'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+1 555 050 0000']], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
            ->assertStatus(200)->assertJsonPath('postalAddress.lines', ['2 Sample Street'])->assertJsonPath('emergencyContact.name', 'Sample Contact');
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['email' => null, 'postalAddress' => null], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');

        $this->assertSame('2 Sample Street', $this->fresh($person)->postal_line_1, 'A change that touches what the import brings changes nothing.');
    }

    public function test_a_blank_detail_or_date_of_birth_is_refused_and_removes_nothing(): void
    {
        $person = $this->person();
        $own = $this->signedIn($person);
        $admin = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $path = '/api/v1/people/'.$person->public_id;

        foreach (['email' => ' ', 'phone' => '', 'emergencyContact' => ['name' => ' ', 'phone' => '+1 555 060 0000']] as $field => $value) {
            $this->callOperation('PATCH', $path, [$field => $value], $this->withTagOf($path, $own))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        }
        $this->callOperation('PATCH', $path, ['dateOfBirth' => ''], $this->withTagOf($path, $admin))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['dateOfBirth']]]);

        $this->assertSame($person->date_of_birth, $this->fresh($person)->date_of_birth);
        $this->assertNotNull($this->app->make(PersonRepository::class)->getEmail($person));
    }

    public function test_a_date_of_birth_after_today_is_refused_and_today_is_taken(): void
    {
        $admin = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $person = $this->person();
        $today = $this->app->make(PersonAges::class)->today();
        $tomorrow = CarbonImmutable::instance($today)->addDay()->format('Y-m-d');

        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['dateOfBirth' => $tomorrow], $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['dateOfBirth']]]);
        $this->callOperation('POST', '/api/v1/people', ['legalName' => 'Sample Future', 'dateOfBirth' => $tomorrow], $admin)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['dateOfBirth']]]);
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['dateOfBirth' => $today->format('Y-m-d')], $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))
            ->assertStatus(200)->assertJsonPath('dateOfBirth', $today->format('Y-m-d'));
    }

    public function test_nobody_changes_their_own_date_of_birth_whatever_they_hold(): void
    {
        $admin = $this->admin();
        $this->grantRoleTo($admin, $this->role(self::everyPermissionOf([Area::Members])));
        $before = $this->fresh($admin)->date_of_birth;

        $this->callOperation('PATCH', '/api/v1/people/'.$admin->public_id, ['dateOfBirth' => $this->fixture->bornYearsAgo(20)->format('Y-m-d')], $this->withTagOf('/api/v1/people/'.$admin->public_id, $this->signedIn($admin)))
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame($before, $this->fresh($admin)->date_of_birth);
    }

    public function test_the_legal_name_is_set_and_the_date_of_birth_corrected_under_a_role_only(): void
    {
        $person = $this->person();
        $charged = $this->person();
        $this->swap(ContactDetailsOwnership::class, new ChargedPeople([$charged->id]));
        $own = $this->signedIn($person);
        $admin = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $path = '/api/v1/people/'.$person->public_id;
        $day = $this->fixture->bornYearsAgo(25)->format('Y-m-d');

        $this->callOperation('PUT', $path.'/legalName', ['legalName' => 'A New Name'], $this->withTagOf($path, $own))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        // Their own, once on record, is changed by another person only (PRM-10).
        $this->callOperation('PATCH', $path, ['dateOfBirth' => $day], $this->withTagOf($path, $own))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->callOperation('PUT', $path.'/legalName', ['legalName' => 'A New Name'], $this->withTagOf($path, $admin))->assertStatus(200)->assertJsonPath('legalName', 'A New Name')->assertJsonPath('displayName', 'A New Name');
        $this->callOperation('PATCH', $path, ['dateOfBirth' => $day], $this->withTagOf($path, $admin))->assertStatus(200)->assertJsonPath('dateOfBirth', $day);
        $this->callOperation('PATCH', $path, ['dateOfBirth' => null], $this->withTagOf($path, $admin))->assertStatus(200)->assertJsonPath('dateOfBirth', null);
        $this->callOperation('PUT', $path.'/legalName', ['legalName' => 'A New Name', 'nickname' => 'x'], $this->withTagOf($path, $admin))->assertStatus(400);

        $this->assertSame('A New Name', $this->fresh($person)->display_name);
        $this->assertNull($this->fresh($person)->date_of_birth);
        $this->callOperation('PUT', '/api/v1/people/'.$charged->public_id.'/legalName', ['legalName' => 'Another'], $this->withTagOf('/api/v1/people/'.$charged->public_id, $admin))->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->callOperation('PATCH', '/api/v1/people/'.$charged->public_id, ['dateOfBirth' => null], $this->withTagOf('/api/v1/people/'.$charged->public_id, $admin))->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->assertNotNull($this->fresh($charged)->date_of_birth);
    }

    public function test_the_operations_under_a_role_answer_another_person_s_id_as_one_that_does_not_exist(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $as = $this->signedIn($guardian);

        foreach ([['PUT', '/legalName', ['legalName' => 'X']], ['GET', '/possibleDuplicates', null]] as [$method, $tail, $body]) {
            $child = $this->callOperation($method, '/api/v1/people/'.$minor->public_id.$tail, $body, $as);
            $missing = $this->callOperation($method, '/api/v1/people/'.$this->unknownId().$tail, $body, $as);
            $this->assertSame(403, $child->getStatusCode(), 'A relationship gives nothing under a role.');
            $this->assertSame($missing->json(), $child->json(), 'The answer is the same whether or not the person is on record.');
        }
        $path = '/api/v1/people/'.$minor->public_id;
        // A guardian changes their child's details, and not the date of birth, which only a role corrects (PRM-10).
        $this->callOperation('PATCH', $path, ['dateOfBirth' => null], $this->withTagOf($path, $as))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.dateOfBirth.edit');
    }

    public function test_list_possible_duplicates_lists_whom_a_person_looks_like_by_page(): void
    {
        $as = $this->signedIn($this->staff([Permission::MembersPersonListView, Permission::MembersPersonView]));
        $person = $this->person();
        $alike = [];
        foreach ([1, 2, 3] as $count) {
            $alike[] = $this->asSomeone(fn (): Person => $this->fixture->person(34, $person->display_name));
        }

        $first = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/possibleDuplicates?limit=2', headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/possibleDuplicates?limit=2&cursor='.$first->json('nextCursor'), headers: $as)->assertStatus(200);

        $this->assertCount(2, (array) $first->json('items'));
        $this->assertNull($second->json('nextCursor'));
        $this->assertEqualsCanonicalizing(array_map(static fn (Person $one): string => $one->public_id, $alike), [...$first->json('items.*.id'), ...$second->json('items.*.id')]);
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId().'/possibleDuplicates', headers: $as)->assertStatus(404);
    }
}
