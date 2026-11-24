<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Http\Controllers\Api\People\SetPersonLegalName;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\People\LegalNameChangeReasonColumn;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\People\ChargedPeople;

/**
 * The lock on a legal name (docs/design.md MEM-13, MEM-18, AUD-1, MIG-25). A person's legal name is
 * locked while a check of a government ID made by somebody else is on record, derived each time: a
 * check of a proof of address alone does not lock it, nor a check a person made of themselves, and a
 * merge that moves a check moves the lock. The person and a guardian change it by changePerson until
 * then, and are refused after, the display name still theirs. An admin who may correct names changes a
 * locked one by setPersonLegalName with a reason, which the trail keeps with the change, never their
 * own. Whoever records an ID check sends the name as the ID shows it, only with a government ID, even
 * while the import source is in charge of the details, and never over a name an earlier check
 * accepted. While the column that keeps the reason is pending, a locked name is not changed by an
 * admin, and an unlocked one is. A page of people reads the lock in one statement.
 */
final class LegalNameLockTest extends IdentityChecksTestCase
{
    public function test_a_check_of_a_government_id_by_somebody_else_locks_and_nothing_else_does(): void
    {
        $person = $this->person();
        $kept = $this->person();
        $merged = $this->person();
        $as = $this->signedIn($this->staff(self::CHECKER));
        $locked = fn (Person $whose): mixed => $this->callOperation('GET', '/api/v1/people/'.$whose->public_id, headers: $as)->assertStatus(200)->json('legalNameLocked');

        $this->assertFalse($locked($person));
        $this->checkOf($person, $this->person(), IdentityDocumentType::ProofOfAddress);
        $this->assertFalse($locked($person), 'A proof of address alone does not lock it.');
        $this->checkOf($person, $person, IdentityDocumentType::Passport);
        $this->assertFalse($locked($person), 'A check of one\'s own, as a merge can leave, does not lock it.');
        $this->checkOf($person, $this->person(), IdentityDocumentType::DrivingLicense);
        $this->assertTrue($locked($person));

        $this->checkOf($merged, $this->person(), IdentityDocumentType::IdCard);
        $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonRecords::class)->setLegalName($kept, $merged->legal_name));
        $this->assertFalse($locked($kept));
        $this->assertInstanceOf(Person::class, $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged)));
        $this->assertTrue($locked($kept), 'The merged person\'s check locks the kept record.');
    }

    public function test_the_person_and_a_guardian_change_it_until_the_lock_and_are_refused_after(): void
    {
        $person = $this->person();
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $own = $this->signedIn($person);
        $parent = $this->signedIn($guardian);
        $path = '/api/v1/people/'.$person->public_id;
        $childPath = '/api/v1/people/'.$minor->public_id;

        $this->callOperation('PATCH', $path, ['legalName' => 'Own Before'], $this->withTagOf($path, $own))->assertStatus(200)->assertJsonPath('legalName', 'Own Before')->assertJsonPath('legalNameLocked', false);
        $this->callOperation('PATCH', $childPath, ['legalName' => 'Child Before'], $this->withTagOf($childPath, $parent))->assertStatus(200)->assertJsonPath('legalName', 'Child Before');
        $this->checkOf($person, $this->person());
        $this->checkOf($minor, $this->person());

        foreach (['the person' => [$path, $own, $person], 'a guardian' => [$childPath, $parent, $minor]] as $who => [$at, $as, $whose]) {
            $before = $this->fresh($whose);
            $this->callOperation('PATCH', $at, ['legalName' => 'After The Check', 'displayName' => 'Not Either'], $this->withTagOf($at, $as))->assertStatus(422)
                ->assertJsonPath('error.code', 'legalNameLocked')->assertJsonPath('error.message', 'You can\'t change this legal name after the ID check. An admin can change it.');
            $this->assertSame([$before->legal_name, $before->display_name], [$this->fresh($whose)->legal_name, $this->fresh($whose)->display_name], "For {$who}, the call is refused whole.");
            $this->callOperation('PATCH', $at, ['displayName' => 'Shown After'], $this->withTagOf($at, $as))->assertStatus(200)->assertJsonPath('displayName', 'Shown After')->assertJsonPath('legalNameLocked', true);
            $this->callOperation('PATCH', $at, ['legalName' => $before->legal_name], $this->withTagOf($at, $as))->assertStatus(200)->assertJsonPath('legalName', $before->legal_name);
        }
        $this->callOperation('PATCH', $path, ['legalName' => 'By An Admin Here'], $this->withTagOf($path, $this->signedIn($this->staff(self::CHECKER))))->assertStatus(422)->assertJsonPath('error.code', 'legalNameLocked');
    }

    public function test_an_admin_who_may_correct_names_changes_a_locked_one_with_a_reason_and_never_their_own(): void
    {
        $person = $this->person();
        $admin = $this->staff(self::CHECKER);
        $as = $this->signedIn($admin);
        $path = '/api/v1/people/'.$person->public_id.'/legalName';
        $this->checkOf($person, $this->person());
        $this->checkOf($admin, $this->person());

        $this->callOperation('PUT', $path, ['legalName' => 'Without A Reason'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400)
            ->assertJsonPath('error.fields.reason', 'Say why the legal name changes.');
        $this->callOperation('PUT', $path, ['legalName' => 'Without A Reason', 'reason' => 'Name changed at marriage.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($this->staff(self::READER))))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.legalName.edit');
        $this->assertNotSame('Without A Reason', $this->fresh($person)->legal_name);
        $this->callOperation('PUT', $path, ['legalName' => 'With A Reason', 'reason' => 'Name changed at marriage.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)
            ->assertJsonPath('legalName', 'With A Reason')->assertJsonPath('legalNameLocked', true);
        $this->assertSame('Name changed at marriage.', $this->fresh($person)->legal_name_change_reason);
        $this->assertSame(['Name changed at marriage.', 'setPersonLegalName', $admin->public_id], $this->lastReason($person));
        $this->callOperation('PUT', $path, ['legalName' => 'Again With A Reason', 'reason' => 'Name changed at marriage.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $this->assertSame(['Name changed at marriage.', 'setPersonLegalName', $admin->public_id], $this->lastReason($person), 'A change holds its own reason, the same words as the last.');
        $this->callOperation('PUT', $path, ['legalName' => 'Again With A Reason'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);

        $this->callOperation('PUT', '/api/v1/people/'.$admin->public_id.'/legalName', ['legalName' => 'My Own', 'reason' => 'Mine.'], $this->withTagOf('/api/v1/people/'.$admin->public_id, $as))->assertStatus(422)
            ->assertJsonPath('error.code', 'ownRecord')->assertJsonPath('error.message', 'You can\'t change your own legal name after your ID check. Another admin can.');
        $this->assertNotSame('My Own', $this->fresh($admin)->legal_name);
    }

    public function test_before_the_lock_an_admin_sets_it_without_a_reason_and_the_earlier_reason_is_cleared(): void
    {
        $person = $this->person();
        $as = $this->signedIn($this->staff(self::CHECKER));
        $path = '/api/v1/people/'.$person->public_id.'/legalName';

        $this->callOperation('PUT', $path, ['legalName' => 'First Set', 'reason' => 'Typed wrong at joining.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $this->assertSame('Typed wrong at joining.', $this->fresh($person)->legal_name_change_reason);
        $this->callOperation('PUT', $path, ['legalName' => 'Second Set'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('legalName', 'Second Set');

        $this->assertNull($this->fresh($person)->legal_name_change_reason, 'Each change keeps its own reason, or none.');
        $this->assertNull($this->lastReason($person)[0]);
    }

    public function test_whoever_records_the_check_corrects_the_name_with_a_government_id_only(): void
    {
        $person = $this->person();
        $charged = $this->person();
        $this->app->instance(ContactDetailsCharge::class, new ChargedPeople([$charged->id]));
        $checker = $this->staff(self::CHECKER);
        $as = $this->signedIn($checker);

        $this->callOperation('POST', $this->checksOf($person), ['documentType' => 'proofOfAddress', 'legalName' => 'From A Bill'], $as)->assertStatus(400)
            ->assertJsonPath('error.fields.legalName', 'Send the legal name with a check of a government ID.');
        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count());
        $this->callOperation('POST', $this->checksOf($person), ['documentType' => 'passport', 'legalName' => ' As The Passport Shows '], $as)->assertStatus(201);
        $this->assertSame(['As The Passport Shows', 'As The Passport Shows'], [$this->fresh($person)->legal_name, $this->fresh($person)->display_name], 'Written through the one write path, the display name with it.');
        $this->assertSame([null, 'recordIdentityCheck', $checker->public_id], $this->lastReason($person));
        $this->callOperation('POST', $this->checksOf($charged), ['documentType' => 'idCard', 'legalName' => 'Seen With The ID'], $as)->assertStatus(201);
        $this->assertSame('Seen With The ID', $this->fresh($charged)->legal_name, 'The import\'s charge of the details does not refuse it.');

        $entries = DB::table('audit_entries')->where('record_type', 'person')->where('record_public_id', $person->public_id)->count();
        $this->callOperation('POST', $this->checksOf($person), ['documentType' => 'idCard', 'legalName' => 'Another Name'], $this->signedIn($this->staff(self::CHECKER)))->assertStatus(422)
            ->assertJsonPath('error.code', 'legalNameLocked')->assertJsonPath('error.message', 'You can\'t change a legal name that an earlier ID check accepted. An admin can change it.');
        $this->assertSame(1, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count(), 'Nothing is recorded.');
        $this->callOperation('POST', $this->checksOf($person), ['documentType' => 'idCard', 'legalName' => 'As The Passport Shows'], $as)->assertStatus(201);
        $this->assertSame(2, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count());
        $this->assertSame($entries, DB::table('audit_entries')->where('record_type', 'person')->where('record_public_id', $person->public_id)->count(), 'The same name writes nothing.');
        $this->callOperation('POST', $this->checksOf($checker), ['documentType' => 'passport', 'legalName' => 'My Own Name'], $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertNotSame('My Own Name', $this->fresh($checker)->legal_name);
    }

    public function test_while_the_reason_s_column_is_pending_a_locked_name_and_a_reason_are_refused_and_an_unlocked_change_is_taken(): void
    {
        $locked = $this->person();
        $open = $this->person();
        $this->checkOf($locked, $this->person());
        $as = $this->signedIn($this->staff(self::CHECKER));

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE people DROP COLUMN legal_name_change_reason');
            });
            $this->app->instance(LegalNameChangeReasonColumn::class, new LegalNameChangeReasonColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(PersonRecords::class);
            $this->app->forgetInstance(SetPersonLegalName::class);

            $pending = 'You can\'t change a legal name accepted at an ID check until the update finishes.';
            $this->callOperation('PUT', '/api/v1/people/'.$locked->public_id.'/legalName', ['legalName' => 'Not Yet'], $this->withTagOf('/api/v1/people/'.$locked->public_id, $as))->assertStatus(400)->assertJsonPath('error.fields.legalName', $pending);
            $this->callOperation('PUT', '/api/v1/people/'.$open->public_id.'/legalName', ['legalName' => 'Not With A Reason', 'reason' => 'A reason.'], $this->withTagOf('/api/v1/people/'.$open->public_id, $as))->assertStatus(400)
                ->assertJsonPath('error.fields.reason', $pending);
            $this->callOperation('PUT', '/api/v1/people/'.$open->public_id.'/legalName', ['legalName' => 'Taken Now'], $this->withTagOf('/api/v1/people/'.$open->public_id, $as))->assertStatus(200)->assertJsonPath('legalName', 'Taken Now');
            $this->assertSame([$locked->legal_name, 'Taken Now'], [DB::table('people')->where('id', $locked->id)->value('legal_name'), DB::table('people')->where('id', $open->id)->value('legal_name')]);
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_merge_never_chooses_between_two_legal_names_where_the_merged_one_is_locked(): void
    {
        $as = $this->signedIn($this->admin());
        $merge = fn (Person $kept, Person $merged): TestResponse => $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merge', ['mergedPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, $as));
        [$kept, $merged] = [$this->person(), $this->person()];
        $this->checkOf($merged, $this->person());

        $merge($kept, $merged)->assertStatus(409)->assertJsonPath('error.code', 'legalNameConflict')
            ->assertJsonPath('error.message', 'These two records have different legal names, and an ID check accepted one of them. Correct the legal name first, then merge.');
        $this->assertNull($this->fresh($merged)->merged_into_person_id);

        $same = $this->person();
        $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonRecords::class)->setLegalName($same, $this->fresh($merged)->legal_name));
        $merge($same, $merged)->assertStatus(200);
        $this->assertTrue($this->callOperation('GET', '/api/v1/people/'.$same->public_id, headers: $as)->json('legalNameLocked'), 'The same name: the checks move and lock the kept record.');

        [$open, $unlocked] = [$this->person(), $this->person()];
        $merge($open, $unlocked)->assertStatus(200);

        [$lockedKept, $other] = [$this->person(), $this->person()];
        $this->checkOf($lockedKept, $this->person());
        $merge($lockedKept, $other)->assertStatus(200);
        $this->assertSame($lockedKept->legal_name, $this->fresh($lockedKept)->legal_name, 'The kept record\'s locked name stays, and nothing is chosen between.');
    }

    public function test_a_reader_of_the_trail_who_may_not_see_the_legal_name_gets_no_reason(): void
    {
        $person = $this->person();
        $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/legalName', ['legalName' => 'Read By Few', 'reason' => 'Only for the profile.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($this->staff(self::CHECKER))))->assertStatus(200);
        $auditor = $this->person();
        $this->give($auditor, $this->role([Permission::SystemAuditEntryView]));

        $response = $this->callOperation('GET', '/api/v1/auditEntries?recordType=person&recordId='.$person->public_id, headers: $this->signedIn($auditor))->assertStatus(200);

        $this->assertStringNotContainsString('Only for the profile.', (string) $response->getContent());
        $this->assertStringContainsString('legalNameChangeReason', (string) $response->getContent(), 'The entry names the field, without its value.');
    }

    public function test_a_page_of_people_reads_the_lock_in_one_statement(): void
    {
        $as = $this->signedIn($this->staff(self::CHECKER));
        $few = 'Few'.bin2hex(random_bytes(4));
        $many = 'Many'.bin2hex(random_bytes(4));
        $checker = $this->person();
        foreach ([$few => 2, $many => 6] as $tag => $count) {
            for ($n = 0; $n < $count; $n++) {
                $person = $this->asSomeone(fn (): Person => $this->fixture->person(30, "{$tag} Member {$n}"));
                if ($n % 2 === 0) {
                    $this->checkOf($person, $checker);
                }
            }
        }

        $fewCount = $this->statementsOnChecks(fn (): TestResponse => $this->callOperation('GET', '/api/v1/people?search='.$few, headers: $as)->assertStatus(200));
        $manyCount = $this->statementsOnChecks(fn (): TestResponse => $this->callOperation('GET', '/api/v1/people?search='.$many, headers: $as)->assertStatus(200));
        $rows = (array) $this->callOperation('GET', '/api/v1/people?search='.$many, headers: $as)->assertStatus(200)->json('items');

        $this->assertSame(1, $fewCount);
        $this->assertSame($fewCount, $manyCount);
        $this->assertSame(3, count(array_filter(array_column($rows, 'legalNameLocked'))));
    }

    /**
     * The reason, the operation and the actor of the latest audit entry that changed a person's legal
     * name, read from the trail by a system admin.
     *
     * @param  Person  $person  The person.
     * @return array{0: mixed, 1: mixed, 2: mixed}
     */
    private function lastReason(Person $person): array
    {
        $items = (array) $this->callOperation('GET', '/api/v1/auditEntries?recordType=person&recordId='.$person->public_id, headers: $this->signedIn($this->admin()))->assertStatus(200)->json('items');
        foreach ($items as $entry) {
            $this->assertIsArray($entry);
            /** @var list<array{field: string, after: mixed}> $changes */
            $changes = $entry['changes'];
            $fields = array_column($changes, 'after', 'field');
            if (array_key_exists('legalName', $fields)) {
                $this->assertArrayHasKey('legalNameChangeReason', $fields, 'Each change of the legal name names its reason.');

                return [$fields['legalNameChangeReason'], $entry['operationId'], $entry['actor']['personId'] ?? null];
            }
        }
        $this->fail('No entry changed the legal name.');
    }

    /**
     * How many statements a call ran that read the identity checks.
     *
     * @param  \Closure(): TestResponse<Response>  $call  The call.
     */
    private function statementsOnChecks(\Closure $call): int
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use (&$count): void {
            if (str_contains($query->sql, '"identity_checks"')) {
                $count++;
            }
        });
        $call();
        $counted = $count;

        return $counted;
    }
}
