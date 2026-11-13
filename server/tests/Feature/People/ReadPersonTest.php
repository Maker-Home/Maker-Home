<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;
use App\Services\Audit\AuditChainVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * readPerson (docs/design.md SEC-10, PRM-15, ADM-2): one operation for every caller, whose answer carries
 * only the fields of the visibility classes the caller may see for that person. A person reaches their
 * own record, a payer and another adult of the household the account, a guardian a young person's
 * profile until their eighteenth birthday, and a holder of a role everyone's; any other record is not
 * found, exactly as one that does not exist. A holder of a role opening another person's record, with no
 * relationship to them, is recorded as a sensitive read (AUD-2).
 */
final class ReadPersonTest extends PeopleOperationsTestCase
{
    /** The fields of every class a person sees of themselves: all but what admins record. */
    private const array OWN_FIELDS = [
        'id', 'name', 'email', 'phone', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'guardianOf',
        'inChargeElsewhere', 'dateOfBirth', 'signInAddress', 'secondFactorSetUp', 'householdId', 'suspended',
    ];

    public function test_a_member_reads_their_own_record_with_the_fields_of_their_classes(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->personWithEveryDetail());

        $response = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($person))->assertStatus(200);

        $this->assertSame(self::OWN_FIELDS, array_keys((array) $response->json()));
        $this->assertSame($person->name, $response->json('name'));
        $this->assertSame($person->date_of_birth, $response->json('dateOfBirth'));
        $this->assertSame(['channel' => 'email', 'providerId' => null, 'address' => $response->json('email'), 'working' => true, 'notWorkingReason' => null, 'tiedBy' => null], $response->json('contactPoints.0'));
        $this->assertSame(['name' => $person->emergency_contact_name, 'phone' => $person->emergency_contact_phone, 'relationship' => 'Friend'], $response->json('emergencyContact'));
        $this->assertNull($response->json('signInAddress'));
        $this->assertFalse($response->json('suspended'));
    }

    public function test_a_personal_token_reads_the_same_record(): void
    {
        $person = $this->person();

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($person, TokenScope::PersonalToken))
            ->assertStatus(200)->assertJsonPath('id', $person->public_id);
    }

    public function test_an_admin_sees_more_of_another_person_and_the_date_of_birth_only_with_the_permission_for_it(): void
    {
        $person = $this->person();
        $viewer = $this->staff(Level::View);
        $worker = $this->staff(Level::Work);

        $seen = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($viewer))->assertStatus(200)->json();
        $worked = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($worker))->assertStatus(200)->json();

        $this->assertArrayHasKey('createdAt', $seen);
        $this->assertArrayHasKey('suspension', $seen);
        $this->assertArrayHasKey('signInAddress', $seen);
        $this->assertArrayHasKey('householdId', $seen);
        $this->assertArrayNotHasKey('dateOfBirth', $seen, 'The date of birth is seen only with members.person.viewAge.');
        $this->assertSame($person->date_of_birth, $worked['dateOfBirth']);
    }

    public function test_a_payer_and_another_adult_of_the_household_see_the_account_and_no_more(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'household' => $household] = $this->asSomeone(fn (): array => $this->fixture->household());

        $byPayer = $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $this->signedIn($payer))->assertStatus(200);
        $byAdult = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $this->signedIn($adult))->assertStatus(200);

        $this->assertSame(['id', 'name', 'householdId', 'suspended'], array_keys((array) $byPayer->json()));
        $this->assertSame($household->public_id, $byPayer->json('householdId'));
        $this->assertSame(['id', 'name', 'householdId', 'suspended'], array_keys((array) $byAdult->json()));
    }

    public function test_a_guardian_reads_their_ward_s_profile_and_stops_on_the_ward_s_eighteenth_birthday(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(17));
        $as = $this->signedIn($guardian);
        $birthday = CarbonImmutable::createFromFormat('!Y-m-d', (string) $minor->date_of_birth, 'UTC')?->addYears(18)->setTime(12, 0);
        $this->assertInstanceOf(CarbonImmutable::class, $birthday);

        $this->travelTo($birthday->subDay());
        $ward = $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $as)->assertStatus(200);
        $this->assertSame(['id', 'name', 'email', 'phone', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'guardianOf', 'inChargeElsewhere'], array_keys((array) $ward->json()));
        $this->assertSame([['id' => $guardian->public_id, 'name' => $guardian->name]], $ward->json('guardians'));

        $this->travelTo($birthday);
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_guardian_s_own_record_names_their_ward_and_the_ward_s_names_no_guardian_it_may_not_name(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());

        $this->callOperation('GET', '/api/v1/people/'.$guardian->public_id, headers: $this->signedIn($guardian))
            ->assertStatus(200)->assertJsonPath('guardianOf', [['id' => $minor->public_id, 'name' => $minor->name]]);
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $this->signedIn($minor))
            ->assertStatus(200)->assertJsonPath('guardians', []);
    }

    public function test_another_person_s_record_is_not_found_exactly_as_one_that_does_not_exist(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $stranger = $this->person();

        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId(), headers: $this->signedIn($stranger))->assertStatus(404);
        $cases = [
            'a stranger' => [$stranger, $payer],
            'a young person of the household' => [$minor, $adult],
            'a guardian of another young person' => [$guardian, $minor],
        ];
        foreach ($cases as $case => [$caller, $subject]) {
            $other = $this->callOperation('GET', '/api/v1/people/'.$subject->public_id, headers: $this->signedIn($caller))->assertStatus(404);
            $this->assertSame($missing->json(), $other->json(), "For {$case}, another person's record answers as one that does not exist.");
        }
    }

    public function test_an_admin_opening_another_person_s_record_is_recorded_as_a_sensitive_read_and_no_other_reading_is(): void
    {
        $person = $this->person();
        $viewer = $this->staff(Level::View);
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        $guardianAdmin = $payer;
        $this->give($guardianAdmin, $this->role(['members' => Level::View->value]));

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($viewer))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$viewer->public_id, headers: $this->signedIn($viewer))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $this->signedIn($guardianAdmin))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $this->signedIn($adult))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId(), headers: $this->signedIn($viewer))->assertStatus(404);

        $reads = DB::table('audit_entries')->where('kind', 'sensitiveRead')
            ->whereIn('record_public_id', [$person->public_id, $viewer->public_id, $minor->public_id, $payer->public_id])->get();
        $this->assertCount(1, $reads, 'Only the admin opening another person by a role is a sensitive read.');
        $read = $reads->first();
        $this->assertNotNull($read);
        $this->assertSame(['person', $person->public_id, 'read', $viewer->public_id, 'readPerson', '[]'], [
            $read->record_kind, $read->record_public_id, $read->action, $read->actor_person_id, $read->operation_id, $read->changes,
        ]);
        $this->assertTrue($this->app->make(AuditChainVerifier::class)->verify()->isWhole(), 'The read is chained like any other entry.');
    }

    public function test_an_undeclared_field_and_no_credential_are_refused(): void
    {
        $person = $this->person();

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?fields=all', headers: $this->signedIn($person))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['fields']]]);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }
}
