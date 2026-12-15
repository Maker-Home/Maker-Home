<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\People\SuppressionReason;
use App\Models\People\Person;
use App\Services\Notifications\SuppressionListService;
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
 * refused, exactly as one that does not exist is.
 */
final class ReadPersonTest extends PeopleOperationsTestCase
{
    /** The fields of every class a person sees of themselves: all but what admins record. */
    private const array OWN_FIELDS = [
        'id', 'etag', 'displayName', 'legalName', 'legalNameLocked', 'email', 'emailConfirmed', 'phone', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'guardianOf',
        'inChargeElsewhere', 'importedAt', 'photoUrl', 'useGravatar', 'dateOfBirth', 'statedAge', 'under18', 'signInAddress', 'secondFactorSetUp', 'privatePhoto', 'householdId', 'suspended', 'status',
        'plan', 'paidThrough', 'registrationBlockedUntil', 'referralCode', 'referrals', 'unlinkedChatAccounts', 'profileFields', 'mayBeTexted', 'household', 'memberships', 'roles', 'noShowWarning', 'balance', 'programFields',
    ];

    public function test_a_member_reads_their_own_record_with_the_fields_of_their_classes(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->personWithEveryDetail());

        $response = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($person))->assertStatus(200);

        $this->assertSame(self::OWN_FIELDS, array_keys((array) $response->json()));
        $this->assertSame([$person->display_name, $person->legal_name], [$response->json('displayName'), $response->json('legalName')]);
        $this->assertSame($person->date_of_birth, $response->json('dateOfBirth'));
        $this->assertSame(['channel' => 'email', 'plugin' => null, 'address' => $response->json('email'), 'working' => true, 'suppressionReason' => null, 'linkedBy' => null], ApiTestCase::withoutTags($response->json('contactPoints.0')));
        $this->assertSame(['name' => $person->emergency_contact_name, 'phone' => $person->emergency_contact_phone, 'relationship' => 'Friend'], ApiTestCase::withoutTags($response->json('emergencyContact')));
        $this->assertNull($response->json('signInAddress'));
        $this->assertFalse($response->json('suspended'));
        $this->assertNull($response->json('status'), 'No membership covers them, so they stand nowhere.');
    }

    public function test_an_email_address_on_the_do_not_send_list_reads_as_not_working_with_the_reason(): void
    {
        $person = $this->person();
        $email = (string) $this->emailOf($person);
        $this->asSomeone(fn (): bool => DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($email, SuppressionReason::Bounced, null)));

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($person))->assertStatus(200)
            ->assertJsonPath('contactPoints.0.address', $email)->assertJsonPath('contactPoints.0.working', false)->assertJsonPath('contactPoints.0.suppressionReason', 'bounced');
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

    public function test_an_admin_who_can_look_a_person_up_sees_the_whole_record_the_date_of_birth_included(): void
    {
        $person = $this->person();
        $read = fn (Permission ...$permissions): array => (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($this->staff(array_values($permissions))))->assertStatus(200)->json();

        $seen = $read(Permission::MembersPersonView, Permission::MembersMembershipView);

        foreach (['displayName', 'legalName', 'email', 'phone', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'signInAddress', 'secondFactorSetUp', 'suspension', 'createdAt', 'householdId', 'status'] as $field) {
            $this->assertArrayHasKey($field, $seen, "{$field} is seen by every admin who can look the person up.");
        }
        foreach (['dateOfBirth', 'statedAge', 'under18'] as $field) {
            $this->assertArrayHasKey($field, $seen, "{$field} is seen with the rest of the private details, by the one permission.");
        }
        $this->assertSame($person->date_of_birth, $seen['dateOfBirth']);
    }

    public function test_a_payer_and_another_adult_of_the_household_see_the_account_and_no_more(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'household' => $household] = $this->asSomeone(fn (): array => $this->fixture->household());

        $byPayer = $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $this->signedIn($payer))->assertStatus(200);
        $byAdult = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $this->signedIn($adult))->assertStatus(200);

        $this->assertSame(['id', 'etag', 'displayName', 'householdId', 'suspended', 'status', 'plan', 'paidThrough', 'registrationBlockedUntil', 'referralCode', 'referrals', 'household', 'memberships', 'noShowWarning', 'balance', 'programFields'], array_keys((array) $byPayer->json()));
        $this->assertSame($household->public_id, $byPayer->json('householdId'));
        $this->assertSame(['id', 'etag', 'displayName', 'householdId', 'suspended', 'status', 'plan', 'paidThrough', 'registrationBlockedUntil', 'referralCode', 'referrals', 'household', 'memberships', 'noShowWarning', 'balance', 'programFields'], array_keys((array) $byAdult->json()));
    }

    public function test_a_guardian_reads_their_child_s_profile_and_stops_on_the_child_s_eighteenth_birthday(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(17));
        $as = $this->signedIn($guardian);
        $birthday = CarbonImmutable::createFromFormat('!Y-m-d', (string) $minor->date_of_birth, 'UTC')?->addYears(18)->setTime(12, 0);
        $this->assertInstanceOf(CarbonImmutable::class, $birthday);

        $this->travelTo($birthday->subDay());
        $child = $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $as)->assertStatus(200);
        $this->assertSame(['id', 'etag', 'displayName', 'legalName', 'legalNameLocked', 'email', 'emailConfirmed', 'phone', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'guardianOf', 'inChargeElsewhere', 'importedAt', 'photoUrl', 'useGravatar', 'profileFields', 'mayBeTexted', 'programFields'], array_keys((array) $child->json()));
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
        $this->asSomeone(fn (): true|Refusal => $this->app->make(GuardianshipRepository::class)->add($secondGuardian, $minor));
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

    public function test_a_payer_who_holds_a_role_sees_more_of_a_household_adult_than_the_household_shows(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $this->grantRoleTo($payer, $this->role(self::everyPermissionOf([Area::Members])));

        $answer = $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $this->signedIn($payer))->assertStatus(200);

        $this->assertSame($adult->date_of_birth, $answer->json('dateOfBirth'), 'The role shows the age class, which a payer\'s relationship does not.');
    }

    public function test_an_undeclared_field_and_no_credential_are_refused(): void
    {
        $person = $this->person();

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?fields=all', headers: $this->signedIn($person))
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['fields']]]);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    /**
     * The address messages to a person go to, as stored.
     *
     * @param  Person  $person  The person.
     */
    private function emailOf(Person $person): ?string
    {
        return $this->app->make(PersonRepository::class)->getEmail($person)?->value;
    }
}
