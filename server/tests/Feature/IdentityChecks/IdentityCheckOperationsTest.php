<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\IdentityChecks\IdentityCheck;
use Illuminate\Support\Facades\DB;

/**
 * The operations of identity checks (docs/design.md MEM-18, SEC-10, PRM-14, AUD-3): an admin
 * whose role edits members records that a person's document was looked at, by its type, as the one who
 * looked and now, and the trail says so; a repeat with the same idempotency key answers the first; a
 * caller who only views, the person themselves, a key and a personal token record none. A person lists
 * their own checks, the newest first, and an admin who views members lists anyone's; another person's
 * are answered as an id that names nobody. Who checked is named only to a caller who may see their name.
 */
final class IdentityCheckOperationsTest extends IdentityChecksTestCase
{
    public function test_an_admin_records_a_check_as_the_one_who_looked_now_and_the_trail_says_who(): void
    {
        $person = $this->person();
        $admin = $this->staff(Level::Edit);

        $response = $this->callOperation('POST', $this->checksOf($person), ['documentType' => 'passport'], $this->signedIn($admin));

        $response->assertStatus(201)->assertJsonPath('personId', $person->public_id)->assertJsonPath('documentType', 'passport')
            ->assertJsonPath('checkedBy.id', $admin->public_id)->assertJsonPath('checkedBy.name', $admin->display_name);
        $this->assertSame(['id', 'personId', 'documentType', 'checkedBy', 'checkedAt'], array_keys((array) $response->json()));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $stored = $this->stored(IdentityCheck::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame([$person->id, IdentityDocumentType::Passport, $admin->id], [$stored->person_id, $stored->document_type, $stored->checked_by_person_id]);
        $this->assertSame($stored->checked_at->utc()->format('Y-m-d\TH:i:s\Z'), $response->json('checkedAt'));
        $entry = DB::table('audit_entries')->where('record_type', 'identityCheck')->where('record_public_id', $stored->public_id)->sole();
        $this->assertSame([$admin->public_id, 'recordIdentityCheck', 'created'], [$entry->actor_person_id, $entry->operation_id, $entry->action]);
    }

    public function test_nobody_records_a_check_of_their_own(): void
    {
        $admin = $this->staff(Level::Edit);

        $this->callOperation('POST', $this->checksOf($admin), ['documentType' => 'passport'], $this->signedIn($admin))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $admin->id)->count());
    }

    public function test_a_repeat_with_the_same_idempotency_key_answers_the_first_and_records_once(): void
    {
        $person = $this->person();
        $headers = [...$this->signedIn($this->staff(Level::Edit)), 'Idempotency-Key' => 'sample-check-'.$this->ids->next()->value];

        $first = $this->callOperation('POST', $this->checksOf($person), ['documentType' => 'idCard'], $headers);
        $second = $this->callOperation('POST', $this->checksOf($person), ['documentType' => 'idCard'], $headers);

        $first->assertStatus(201);
        $this->assertSame([201, $first->getContent()], [$second->getStatusCode(), $second->getContent()]);
        $this->assertSame(1, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count());
    }

    public function test_a_caller_who_only_views_the_person_themselves_a_key_and_a_personal_token_record_none(): void
    {
        $person = $this->person();
        $body = ['documentType' => 'drivingLicense'];

        // On a person's page only a role gives the permission, so a caller without it is told so, ahead of the path.
        $this->callOperation('POST', $this->checksOf($person), $body, $this->signedIn($this->staff(Level::View)))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.identityCheck.record');
        $this->callOperation('POST', $this->checksOf($person), $body, $this->signedIn($person))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $this->checksOf($person), $body, $this->key([Permission::MembersPersonView]))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.identityCheck.record');
        $this->callOperation('POST', $this->checksOf($person), $body, $this->signedIn($this->admin(), TokenScope::PersonalToken))
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', $this->checksOf($person), $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count());
    }

    public function test_a_person_another_caller_may_not_see_is_answered_as_nobody_and_nothing_is_recorded(): void
    {
        $person = $this->person();
        $stranger = $this->signedIn($this->person());
        $body = ['documentType' => 'drivingLicense'];

        // A member holds the permission for nobody, so the operation is refused before any person is looked up.
        $toNobody = $this->callOperation('POST', $this->checksOf($this->unknownId()), $body, $stranger)->assertStatus(403);
        $toHidden = $this->callOperation('POST', $this->checksOf($person), $body, $stranger)->assertStatus(403);
        $this->callOperation('POST', $this->checksOf($this->unknownId()), $body, $this->signedIn($this->staff(Level::Edit)))->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame($toNobody->json(), $toHidden->json());
        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count());
    }

    public function test_an_undeclared_field_and_a_type_that_is_missing_blank_or_unknown_are_refused(): void
    {
        $person = $this->person();
        $admin = $this->signedIn($this->staff(Level::Edit));

        $this->callOperation('POST', $this->checksOf($person), ['documentType' => 'passport', 'documentNumber' => 'X1234567'], $admin)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['documentNumber']]]);
        foreach ([[], ['documentType' => ''], ['documentType' => 'Passport'], ['documentType' => 'birthCertificate'], ['documentType' => 3], ['documentType' => null]] as $body) {
            $this->callOperation('POST', $this->checksOf($person), $body, $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['documentType']]]);
        }
        $this->callOperation('GET', $this->checksOf($person).'?documentType=passport', headers: $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['documentType']]]);

        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count());
    }

    public function test_a_person_lists_their_own_checks_newest_first_without_the_name_of_an_admin_they_may_not_see(): void
    {
        $person = $this->person();
        $admin = $this->staff(Level::Edit);
        $older = $this->checkOf($person, $admin, IdentityDocumentType::DrivingLicense);
        $newer = $this->checkOf($person, $admin, IdentityDocumentType::ProofOfAddress);
        $this->checkOf($this->person(), $admin);
        $own = $this->signedIn($person);

        $first = $this->callOperation('GET', $this->checksOf($person).'?limit=1', headers: $own);
        $next = $this->callOperation('GET', $this->checksOf($person).'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $own);

        $first->assertStatus(200)->assertJsonPath('items.0.id', $newer->public_id)->assertJsonPath('items.0.documentType', 'proofOfAddress');
        $next->assertStatus(200)->assertJsonPath('items.0.id', $older->public_id)->assertJsonPath('items.0.documentType', 'drivingLicense')->assertJsonPath('nextCursor', null);
        $this->assertSame(['id', 'personId', 'documentType', 'checkedAt'], array_keys((array) $first->json('items.0')), 'Who checked is left out for a caller who may not see their name.');
        $this->assertStringNotContainsString($admin->display_name, (string) $first->getContent());
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
    }

    public function test_an_admin_who_views_members_lists_anyones_checks_with_who_checked(): void
    {
        $person = $this->person();
        $checker = $this->staff(Level::Edit);
        $check = $this->checkOf($person, $checker, IdentityDocumentType::IdCard);

        $this->callOperation('GET', $this->checksOf($person), headers: $this->signedIn($this->staff(Level::View)))
            ->assertStatus(200)->assertJsonPath('items.0.id', $check->public_id)->assertJsonPath('items.0.personId', $person->public_id)
            ->assertJsonPath('items.0.checkedBy.id', $checker->public_id)->assertJsonPath('items.0.checkedBy.name', $checker->display_name)
            ->assertJsonPath('nextCursor', null);
    }

    public function test_another_persons_checks_are_answered_as_nobodys_for_each_relationship_and_a_key_without_the_permission(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian, 'minor' => $ward] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $stranger = $this->person();
        $checker = $this->staff(Level::Edit);
        foreach ([$payer, $adult, $minor, $ward] as $subject) {
            $this->checkOf($subject, $checker);
        }
        $missing = $this->callOperation('GET', $this->checksOf($this->unknownId()), headers: $this->signedIn($stranger))->assertStatus(404);

        foreach (['a stranger' => [$stranger, $payer], 'the payer of the household' => [$payer, $adult], 'another adult of the household' => [$adult, $payer], 'a young person of the household' => [$minor, $payer], 'a guardian' => [$guardian, $ward]] as $case => [$caller, $subject]) {
            $hidden = $this->callOperation('GET', $this->checksOf($subject), headers: $this->signedIn($caller))->assertStatus(404);
            $this->assertSame($missing->json(), $hidden->json(), $case);
        }
        $this->callOperation('GET', $this->checksOf($payer), headers: $this->key([Permission::MembersPersonView]))
            ->assertStatus(403)->assertJsonPath('error.permission', 'members.identityCheck.view');
        $this->callOperation('GET', $this->checksOf($payer), headers: $this->signedIn($payer, TokenScope::PersonalToken))
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
