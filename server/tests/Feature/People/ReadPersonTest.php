<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\People\NotWorkingReason;
use App\Models\People\Person;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Notifications\DoNotSendList;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * readPerson (docs/design.md SEC-10, PRM-15, ADM-2): one operation for every caller, whose answer carries
 * only the fields of the visibility classes the caller may see for that person. A person reaches their
 * own record, a payer and another adult of the household the account, a guardian their child's profile
 * until the child's eighteenth birthday, a child their guardians' names and contact details on their own
 * record, and a holder of a role who can look a person up every class of everyone's fields but the date of birth, which keeps
 * its own permission (D219, SEC-6); any other record is
 * refused, exactly as one that does not exist is. A holder of a role opening another person's record, with no
 * relationship to them, is recorded as a sensitive read (AUD-2).
 */
final class ReadPersonTest extends PeopleOperationsTestCase
{
    /** The fields of every class a person sees of themselves: all but what admins record. */
    private const array OWN_FIELDS = [
        'id', 'etag', 'displayName', 'legalName', 'legalNameLocked', 'email', 'emailConfirmed', 'phone', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'guardianOf',
        'inChargeElsewhere', 'importedAt', 'hasPhoto', 'photoKeptAt', 'useGravatar', 'dateOfBirth', 'statedAge', 'under18', 'signInAddress', 'secondFactorSetUp', 'privatePhoto', 'householdId', 'suspended', 'standing',
        'plan', 'paidThrough', 'registrationBlockedUntil', 'referralCode', 'referrals', 'untiedChatAccounts', 'nameFields', 'profileFields', 'mayBeTexted', 'household', 'memberships', 'roles', 'noShowWarning', 'balance', 'courseFields',
    ];

    public function test_a_member_reads_their_own_record_with_the_fields_of_their_classes(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->personWithEveryDetail());

        $response = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($person))->assertStatus(200);

        $this->assertSame(self::OWN_FIELDS, array_keys((array) $response->json()));
        $this->assertSame([$person->display_name, $person->legal_name], [$response->json('displayName'), $response->json('legalName')]);
        $this->assertSame($person->date_of_birth, $response->json('dateOfBirth'));
        $this->assertSame(['channel' => 'email', 'pluginId' => null, 'pluginName' => null, 'address' => $response->json('email'), 'working' => true, 'notWorkingReason' => null, 'tiedBy' => null], ApiTestCase::withoutTags($response->json('contactPoints.0')));
        $this->assertSame(['name' => $person->emergency_contact_name, 'phone' => $person->emergency_contact_phone, 'relationship' => 'Friend'], ApiTestCase::withoutTags($response->json('emergencyContact')));
        $this->assertNull($response->json('signInAddress'));
        $this->assertFalse($response->json('suspended'));
        $this->assertNull($response->json('standing'), 'No membership covers them, so they stand nowhere.');
    }

    public function test_an_email_address_on_the_do_not_send_list_reads_as_not_working_with_the_reason(): void
    {
        $person = $this->person();
        $email = (string) $this->emailOf($person);
        $this->asSomeone(fn (): bool => DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add($email, NotWorkingReason::Bounced, null)));

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($person))->assertStatus(200)
            ->assertJsonPath('contactPoints.0.address', $email)->assertJsonPath('contactPoints.0.working', false)->assertJsonPath('contactPoints.0.notWorkingReason', 'bounced');
    }

    public function test_a_typed_second_address_of_a_person_who_signs_in_reads_as_email_not_confirmed_while_they_are_reached_at_the_sign_in_address(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());

        $response = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($person))->assertStatus(200);

        $this->assertNotSame($response->json('signInAddress'), $response->json('email'));
        $this->assertFalse($response->json('emailConfirmed'));
        $this->assertSame($response->json('signInAddress'), $response->json('contactPoints.0.address'), 'Their messages go to the sign-in address until the second is confirmed (MEM-21).');
    }

    public function test_a_personal_token_reads_the_same_record(): void
    {
        $person = $this->person();

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedInWithPersonalToken($person))
            ->assertStatus(200)->assertJsonPath('id', $person->public_id);
    }

    public function test_an_admin_who_can_look_a_person_up_sees_the_whole_record_but_the_date_of_birth(): void
    {
        $person = $this->person();
        $read = fn (Permission ...$permissions): array => (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($this->staff(array_values($permissions))))->assertStatus(200)->json();

        $seen = $read(Permission::MembersPersonView, Permission::MembersMembershipView);
        $atEdit = $read(Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersDateOfBirthView);

        foreach (['displayName', 'legalName', 'email', 'phone', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'signInAddress', 'secondFactorSetUp', 'suspension', 'createdAt', 'householdId', 'standing'] as $field) {
            $this->assertArrayHasKey($field, $seen, "{$field} is seen by every admin who can look the person up.");
        }
        $this->assertArrayNotHasKey('dateOfBirth', $seen, 'The date of birth keeps a permission of its own.');
        $this->assertArrayNotHasKey('statedAge', $seen, 'So does the age stated in its place.');
        $this->assertArrayNotHasKey('under18', $seen, 'And whether they are under 18.');
        $this->assertSame($person->date_of_birth, $atEdit['dateOfBirth']);
        $this->assertSame(array_keys($seen), array_values(array_diff(array_keys($atEdit), ['dateOfBirth', 'statedAge', 'under18'])), 'The date of birth\'s permission shows no more than the record but the age.');
    }

    public function test_a_payer_and_another_adult_of_the_household_see_the_account_and_no_more(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'household' => $household] = $this->asSomeone(fn (): array => $this->fixture->household());

        $byPayer = $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $this->signedIn($payer))->assertStatus(200);
        $byAdult = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $this->signedIn($adult))->assertStatus(200);

        $this->assertSame(['id', 'etag', 'displayName', 'householdId', 'suspended', 'standing', 'plan', 'paidThrough', 'registrationBlockedUntil', 'referralCode', 'referrals', 'nameFields', 'household', 'memberships', 'noShowWarning', 'balance', 'courseFields'], array_keys((array) $byPayer->json()));
        $this->assertSame($household->public_id, $byPayer->json('householdId'));
        $this->assertSame(['id', 'etag', 'displayName', 'householdId', 'suspended', 'standing', 'plan', 'paidThrough', 'registrationBlockedUntil', 'referralCode', 'referrals', 'nameFields', 'household', 'memberships', 'noShowWarning', 'balance', 'courseFields'], array_keys((array) $byAdult->json()));
    }

    public function test_a_guardian_reads_their_child_s_profile_and_stops_on_the_child_s_eighteenth_birthday(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(17));
        $as = $this->signedIn($guardian);
        $birthday = CarbonImmutable::createFromFormat('!Y-m-d', (string) $minor->date_of_birth, 'UTC')?->addYears(18)->setTime(12, 0);
        $this->assertInstanceOf(CarbonImmutable::class, $birthday);

        $this->travelTo($birthday->subDay());
        $child = $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $as)->assertStatus(200);
        $this->assertSame(['id', 'etag', 'displayName', 'legalName', 'legalNameLocked', 'email', 'emailConfirmed', 'phone', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'guardianOf', 'inChargeElsewhere', 'importedAt', 'hasPhoto', 'photoKeptAt', 'useGravatar', 'nameFields', 'profileFields', 'mayBeTexted', 'courseFields'], array_keys((array) $child->json()));
        $this->assertSame([['id' => $guardian->public_id, 'name' => $guardian->display_name, 'email' => $this->emailOf($guardian), 'phone' => null]], ApiTestCase::withoutTags($child->json('guardians')));

        $this->travelTo($birthday);
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_guardian_s_own_record_names_their_child_and_the_child_s_own_names_their_guardian_with_contact_details(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());

        $this->callOperation('GET', '/api/v1/people/'.$guardian->public_id, headers: $this->signedIn($guardian))
            ->assertStatus(200)->assertJsonPath('guardianOf', [['id' => $minor->public_id, 'name' => $minor->display_name]]);
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $this->signedIn($minor))
            ->assertStatus(200)->assertJsonPath('guardians', [['id' => $guardian->public_id, 'name' => $guardian->display_name, 'email' => $this->emailOf($guardian), 'phone' => null]]);
        $this->callOperation('GET', '/api/v1/people/'.$guardian->public_id, headers: $this->signedIn($minor))->assertStatus(403);
        $secondGuardian = $this->person(45);
        $this->asSomeone(fn (): true|Refusal => $this->app->make(Guardianships::class)->add($secondGuardian, $minor));
        $this->assertSame([$guardian->public_id], $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $this->signedIn($guardian))->json('guardians.*.id'), 'A guardian names no other guardian they share nothing with.');
        $this->assertEqualsCanonicalizing([$guardian->public_id, $secondGuardian->public_id], $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $this->signedIn($minor))->json('guardians.*.id'));
    }

    public function test_guardians_are_listed_only_while_the_child_is_under_18(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(17));
        $birthday = CarbonImmutable::createFromFormat('!Y-m-d', (string) $minor->date_of_birth, 'UTC')?->addYears(18)->setTime(12, 0);
        $this->assertInstanceOf(CarbonImmutable::class, $birthday);
        $staff = $this->staff(self::everyPermissionOf([Area::Members]));

        $this->travelTo($birthday);
        $admin = $this->signedIn($staff);
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('guardians', []);
        $this->callOperation('GET', '/api/v1/people/'.$guardian->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('guardianOf', []);
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $this->signedIn($minor))->assertStatus(200)->assertJsonPath('guardians', []);
    }

    public function test_another_person_s_record_is_refused_exactly_as_one_that_does_not_exist(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $stranger = $this->person();

        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId(), headers: $this->signedIn($stranger))->assertStatus(403);
        $cases = [
            'a stranger' => [$stranger, $payer],
            'a young person of the household' => [$minor, $adult],
            'a guardian of another young person' => [$guardian, $minor],
        ];
        foreach ($cases as $case => [$caller, $subject]) {
            $other = $this->callOperation('GET', '/api/v1/people/'.$subject->public_id, headers: $this->signedIn($caller))->assertStatus(403);
            $this->assertSame($missing->json(), $other->json(), "For {$case}, another person's record answers as one that does not exist.");
        }
    }

    public function test_an_admin_opening_another_person_s_record_is_recorded_as_a_sensitive_read_and_no_other_reading_is(): void
    {
        $person = $this->person();
        $viewer = $this->staff([Permission::MembersPersonListView, Permission::MembersPersonView]);
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        $guardianAdmin = $payer;
        $this->give($guardianAdmin, $this->role(self::everyPermissionOf([Area::Events])));

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($viewer))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$viewer->public_id, headers: $this->signedIn($viewer))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $this->signedIn($guardianAdmin))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $this->signedIn($adult))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId(), headers: $this->signedIn($viewer))->assertStatus(404);

        $reads = DB::table('audit_entries')->where('type', 'sensitiveRead')
            ->whereIn('record_public_id', [$person->public_id, $viewer->public_id, $minor->public_id, $payer->public_id])->get();
        $this->assertCount(1, $reads, 'Only the admin opening another person by a role is a sensitive read.');
        $read = $reads->first();
        $this->assertNotNull($read);
        $this->assertSame(['person', $person->public_id, 'read', $viewer->public_id, 'readPerson', '[]'], [
            $read->record_type, $read->record_public_id, $read->action, $read->actor_person_id, $read->operation_id, $read->changes,
        ]);
        $this->assertTrue($this->app->make(AuditChainVerifier::class)->verify()->isWhole(), 'The read is chained like any other entry.');
    }

    public function test_a_payer_who_sees_more_of_a_household_adult_by_a_role_than_the_household_shows_is_recorded(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $this->give($payer, $this->role(self::everyPermissionOf([Area::Members])));

        $answer = $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $this->signedIn($payer))->assertStatus(200);

        $this->assertSame($adult->date_of_birth, $answer->json('dateOfBirth'), 'The role shows the age class, which a payer\'s relationship does not.');
        $this->assertSame(1, DB::table('audit_entries')->where('type', 'sensitiveRead')->where('record_public_id', $adult->public_id)->where('operation_id', 'readPerson')->count());
    }

    public function test_an_undeclared_field_and_no_credential_are_refused(): void
    {
        $person = $this->person();

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?fields=all', headers: $this->signedIn($person))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['fields']]]);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    /**
     * The address messages to a person go to, as stored.
     *
     * @param  Person  $person  The person.
     */
    private function emailOf(Person $person): ?string
    {
        return $this->app->make(PersonRecords::class)->email($person)?->value;
    }
}
