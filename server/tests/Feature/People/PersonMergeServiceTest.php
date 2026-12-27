<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SignInFactor;
use App\Http\Resources\Audit\AuditEntry;
use App\Listeners\SignIn\EndSessionsOnSuspension;
use App\Models\People\ContactPoint;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Models\People\Suspension;
use App\Models\SignIn\SignInSession;
use App\Services\Audit\AuditReader;
use App\Support\ActedBy;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use App\Support\Audit\RecordGone;
use App\Support\Contract\AtMost;
use App\Support\Hooks\HookAnnouncement;
use App\Support\People\NewPerson;
use App\Support\People\PersonReferenceHolders;
use App\Support\People\UpdateDetailsRequest;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\FakeActorContext;
use Tests\Support\People\FailingReferenceHolder;

/**
 * A merge moves every reference to the merged person to the one kept, in one transaction, with an audit entry for each,
 * keeps exactly one sign-in, and leaves the merged record standing no more (MEM-14).
 */
final class PersonMergeServiceTest extends PeopleTestCase
{
    /** Every column of the people part's tables that refers to a person, as `table.column`. */
    private const array PEOPLE_COLUMNS = [
        'contact_points.person_id', 'guardianships.guardian_person_id', 'guardianships.person_id', 'household_members.person_id',
        'households.payer_person_id', 'people.merged_into_person_id', 'sign_in_address_changes.person_id',
        'sign_in_address_checks.person_id', 'sign_in_address_checks.seen_by_person_id', 'suspensions.lifted_by_person_id',
        'suspensions.person_id', 'suspensions.suspended_by_person_id',
    ];

    private PersonMerger $merger;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->merger = $this->app->make(PersonMerger::class);
    }

    public function test_a_merge_leaves_no_reference_to_the_merged_person_and_an_entry_for_each_move(): void
    {
        $now = CarbonImmutable::now();
        $this->travelTo($now->subYears(30));
        ['guardian' => $oldGuardian, 'minor' => $merged] = $this->fixture->guardianAndMinor(12);
        $this->travelTo($now);
        $kept = $this->fixture->person(42);
        $signIns = $this->app->make(SignInAddressRepository::class);
        $suspensions = $this->app->make(SuspensionRepository::class);
        $signIns->changeOwnAddress($merged, 'merged-'.bin2hex(random_bytes(4)).'@example.org');
        $household = $this->app->make(HouseholdRepository::class)->create($merged);
        $this->assertInstanceOf(Household::class, $household);
        $minor = $this->fixture->person(10);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $minor));
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($merged, $minor));
        $lifted = $this->fixture->suspended();
        $suspensions->reinstate($lifted, ActedBy::person($merged));
        $suspensions->suspend($this->fixture->person(), 'Suspended by the merged person.', ActedBy::person($merged));
        $suspensions->suspend($merged, 'The merged person is suspended.', ActedBy::person($oldGuardian));
        $signIns->recordIdCheck($this->fixture->person(), 'Passport', ActedBy::person($merged), 'seen-'.bin2hex(random_bytes(4)).'@example.org', false);
        $signIns->recordIdCheck($merged, 'Passport', ActedBy::person($oldGuardian), 'seen-'.bin2hex(random_bytes(4)).'@example.org', false);
        $earlier = $this->fixture->person(42);
        $this->assertInstanceOf(Person::class, $this->merger->merge($merged, $earlier, $merged));
        $before = $this->referencesTo($merged);
        $this->assertSame([], array_values(array_diff(self::PEOPLE_COLUMNS, $this->columnsReferringTo($merged))), 'Every column of the part that refers to a person has a row for the merged one, so a holder that skipped one would leave it.');
        $sequence = (int) DB::table('audit_entries')->max('sequence');
        $this->hooks->announced = [];

        $result = $this->merger->merge($kept, $merged, $merged);

        $this->assertSame($kept->id, $result instanceof Person ? $result->id : null);
        $this->assertSame([], $this->referencesTo($merged));
        foreach ($before as [$table, $publicId]) {
            $type = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $this->singular($table)))));
            $moves = DB::table('audit_entries')->where('sequence', '>', $sequence)->where('record_type', $type)
                ->where('record_public_id', $publicId)->where('action', 'updated')->count();
            $this->assertGreaterThanOrEqual(1, $moves, "{$table} {$publicId}");
        }
        $this->assertSame($kept->id, $this->fresh($merged)->merged_into_person_id);
        $this->assertSame($kept->id, $this->fresh($earlier)->merged_into_person_id);
        $this->assertNull($this->app->make(PersonRepository::class)->find($merged->public_id));
        $this->assertSame($kept->id, $this->app->make(HouseholdRepository::class)->getPayer($this->stored(Household::class)->whereKey($household->id)->firstOrFail())->id);
        $this->assertSame([$minor->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(GuardianshipRepository::class)->getChildren($kept)));
        $this->assertSame([[
            'personId' => $kept->public_id,
            'mergedPersonId' => $merged->public_id,
            'signInAddressChangeId' => null,
        ]], $this->announced(HookName::PersonMerged));
    }

    public function test_a_merged_person_s_suspension_and_guardian_follow_them_to_the_person_kept(): void
    {
        ['guardian' => $guardian, 'minor' => $merged] = $this->fixture->guardianAndMinor(12);
        $kept = $this->fixture->person(12);
        $sessions = $this->app->make(SignInSessionRepository::class);
        $session = $sessions->start($kept, SignInFactor::Password, 'Sample browser', '192.0.2.10');
        $suspension = $this->app->make(SuspensionRepository::class)->suspend($merged, 'Left the door propped open.', ActedBy::person($this->fixture->person()));
        $this->assertInstanceOf(Suspension::class, $suspension);
        $this->hooks->announced = [];

        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged));

        $suspensions = $this->app->make(SuspensionRepository::class);
        $this->assertTrue($suspensions->isSuspended($kept));
        $this->assertSame($suspension->id, $suspensions->findCurrent($kept)?->id);
        $this->assertSame([$guardian->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(GuardianshipRepository::class)->getGuardians($kept)));
        $this->assertFalse($sessions->isLive($this->stored(SignInSession::class)->whereKey($session->id)->firstOrFail()), 'The kept person\'s token is refused while the suspension holds.');
        $announced = $this->announced(HookName::MembershipSuspended);
        $this->assertSame([['personId' => $kept->public_id, 'suspensionId' => $suspension->public_id]], $announced);

        ['ids' => $ids, 'details' => $facts] = HookAnnouncement::split($announced[0]);
        $this->app->make(EndSessionsOnSuspension::class)->handle(new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), HookName::MembershipSuspended, HookAnnouncement::VERSION, new \DateTimeImmutable, $ids, [], $facts, null, null, null));
        $this->assertTrue($suspensions->reinstate($kept, ActedBy::person($this->fixture->person())));
        $this->assertFalse($sessions->isLive($this->stored(SignInSession::class)->whereKey($session->id)->firstOrFail()), 'A session made before the suspension arrived stays ended after it is lifted.');
    }

    public function test_the_person_kept_takes_the_date_of_birth_address_and_emergency_contact_it_lacks(): void
    {
        $kept = $this->app->make(PersonRepository::class)->create(new NewPerson('Sample Kept '.bin2hex(random_bytes(4))));
        $merged = $this->fixture->personWithEveryDetail(41);

        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged));

        $stored = $this->fresh($kept);
        $this->assertSame($merged->date_of_birth, $stored->date_of_birth);
        $this->assertSame($merged->postal_line_1, $stored->postal_line_1);
        $this->assertSame($merged->postal_code, $stored->postal_code);
        $this->assertSame($merged->emergency_contact_name, $stored->emergency_contact_name);
        $this->assertSame($merged->emergency_contact_phone, $stored->emergency_contact_phone);
        $this->assertGreaterThanOrEqual(1, $this->entries('person', $kept->public_id, 'updated'), 'What the kept person takes is written through the audit path.');
    }

    public function test_a_merge_that_would_give_the_kept_person_more_than_the_most_guardians_is_refused(): void
    {
        $guardians = $this->app->make(GuardianshipRepository::class);
        $kept = $this->fixture->person(10);
        $merged = $this->fixture->person(10);
        for ($made = 0; $made < AtMost::MOST_IN_RECORD - 1; $made++) {
            $this->assertTrue($guardians->add($this->fixture->person(40), $kept));
        }
        $this->assertTrue($guardians->add($this->fixture->person(40), $merged));
        $this->assertTrue($guardians->add($this->fixture->person(40), $merged));

        $refused = $this->merger->merge($kept, $merged);

        $this->assertRefused(RefusalCode::InvalidArgument, $refused);
        $this->assertNull($this->fresh($merged)->merged_into_person_id);
    }

    public function test_the_kept_person_s_own_address_stands_and_two_dates_of_birth_that_differ_refuse_the_merge(): void
    {
        $kept = $this->fixture->personWithEveryDetail(41);
        $merged = $this->fixture->personWithEveryDetail(41);
        $older = $this->fixture->personWithEveryDetail(42);
        $entries = DB::table('audit_entries')->count();

        $refused = $this->merger->merge($kept, $older);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::DateOfBirthConflict, $refused->code);
        $this->assertNull($this->fresh($older)->merged_into_person_id);
        $this->assertSame($entries, DB::table('audit_entries')->count());

        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged));
        $this->assertSame($kept->postal_line_1, $this->fresh($kept)->postal_line_1);
        $this->assertSame($kept->emergency_contact_name, $this->fresh($kept)->emergency_contact_name);
    }

    public function test_a_merge_waits_for_a_change_of_a_household_the_merged_person_pays_for(): void
    {
        $kept = $this->fixture->person();
        $merged = $this->fixture->person();
        $household = $this->app->make(HouseholdRepository::class)->create($merged);
        $this->assertInstanceOf(Household::class, $household);
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->prepare('SELECT id FROM households WHERE id = ? FOR UPDATE')->execute([$household->id]);

        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL lock_timeout = '200ms'");
            $this->merger->merge($kept, $merged);
            $this->fail('The merge did not wait for the household.');
        } catch (QueryException $waited) {
            $this->assertSame('55P03', $waited->getCode());
        } finally {
            DB::rollBack();
            $other->rollBack();
        }

        $this->assertNull($this->fresh($merged)->merged_into_person_id);
    }

    public function test_the_kept_person_s_history_holds_what_was_written_under_the_merged_id_and_names_the_kept_person(): void
    {
        $kept = $this->fixture->person();
        $merged = $this->fixture->person();
        $this->actors->actingAs(FakeActorContext::person($merged->public_id), fn (): Person|Refusal => $this->app->make(PersonRepository::class)->setLegalName($this->fixture->person(), 'Renamed by the merged person'));
        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged));
        $people = $this->app->make(PersonRepository::class);

        $this->assertSame([$merged->public_id], $people->getMergedIds($kept->public_id));
        $this->assertSame([$merged->public_id => $kept->public_id], $people->resolveMergedIds([$merged->public_id, $kept->public_id]));
        $page = $this->app->make(AuditReader::class)->read(AuditFilter::forPerson($kept->public_id, 'person', $people->getMergedIds($kept->public_id)), new FixedAuditReadAllowance(false));
        $this->assertInstanceOf(AuditPage::class, $page);
        $records = array_map(static fn (AuditEntryView $entry): string => $entry->recordId, $page->entries);
        $this->assertContains($merged->public_id, $records, 'The merged record\'s own entries are in the kept person\'s history.');
        $byMerged = array_values(array_filter($page->entries, static fn (AuditEntryView $entry): bool => $entry->actor->personId === $merged->public_id));
        $this->assertNotSame([], $byMerged, 'What the merged person did is in it too.');
        $this->assertSame($kept->public_id, AuditEntry::of($byMerged[0], $people->resolveMergedIds([$merged->public_id]))->actor->person?->id->value, 'The answer names the person kept, and the entry is not rewritten.');
        $this->assertSame($merged->public_id, $byMerged[0]->actor->personId);
    }

    public function test_exactly_the_chosen_sign_in_is_kept_and_the_other_address_stays_to_be_told(): void
    {
        $kept = $this->fixture->withSignIn();
        $merged = $this->fixture->withSignIn();
        $signIns = $this->app->make(SignInAddressRepository::class);
        $keptAddress = $signIns->findForPerson($kept);
        $mergedAddress = $signIns->findForPerson($merged);

        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged, $merged));

        $this->assertSame($mergedAddress?->id, $signIns->findForPerson($kept)?->id);
        $released = $this->stored(ContactPoint::class)->whereKey($keptAddress?->id)->firstOrFail();
        $this->assertFalse($released->for_sign_in);
        $this->assertSame($kept->id, $released->person_id);
        $this->assertSame(1, $this->stored(ContactPoint::class)->where('person_id', $kept->id)->where('for_sign_in', true)->count());
        $this->assertSame(1, $this->stored(ContactPoint::class)->where('person_id', $kept->id)->where('for_messages', true)->where('type', 'email')->count());
        $change = $signIns->findChange((string) $this->announced(HookName::PersonMerged)[0]['signInAddressChangeId']);
        $this->assertSame($kept->id, $change?->person_id);
        $this->assertSame($keptAddress?->value, $change->previous_address);
        $this->assertSame($mergedAddress?->value, $change->address);

        $records = $this->app->make(PersonRepository::class);
        $records->updateDetails($kept, new UpdateDetailsRequest(changesEmail: true, email: 'later-'.bin2hex(random_bytes(4)).'@example.org'));
        $records->updateDetails($kept, new UpdateDetailsRequest(changesEmail: true));
        $this->assertSame($keptAddress?->value, $signIns->findChange($change->public_id)?->previous_address);
    }

    public function test_every_holder_is_told_whose_sign_in_is_kept(): void
    {
        $holder = new FailingReferenceHolder;
        $this->app->make(PersonReferenceHolders::class)->register(static fn (): FailingReferenceHolder => $holder);
        $kept = $this->fixture->withSignIn();
        $merged = $this->fixture->withSignIn();

        try {
            $this->merger->merge($kept, $merged, $merged);
            $this->fail('The merge did not fail.');
        } catch (\RuntimeException) {
        }

        $this->assertSame($merged->id, $holder->asked?->from->id);
        $this->assertSame($kept->id, $holder->asked->to->id);
        $this->assertSame($merged->id, $holder->asked->keepSignInOf?->id);
        $this->assertTrue($holder->asked->keepsSignInOfMerged());
    }

    public function test_no_writer_writes_about_a_person_merged_while_it_held_them(): void
    {
        ['household' => $household, 'payer' => $payer] = $this->fixture->household();
        ['guardian' => $guardian, 'minor' => $minor] = $this->fixture->guardianAndMinor();
        $adult = $this->fixture->person();
        $kept = $this->fixture->person();
        $merged = $this->fixture->person();
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $merged));
        $signIns = $this->app->make(SignInAddressRepository::class);
        $check = $signIns->recordIdCheck($merged, 'Passport', ActedBy::person($adult), 'seen-'.bin2hex(random_bytes(4)).'@example.org', false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);
        $staleMinor = $this->fresh($minor);
        $stale = $this->fresh($merged);
        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged));
        $this->assertInstanceOf(Person::class, $this->merger->merge($this->fixture->person(12), $minor));
        $records = $this->app->make(PersonRepository::class);
        $suspensions = $this->app->make(SuspensionRepository::class);
        $guardianships = $this->app->make(GuardianshipRepository::class);
        $households = $this->app->make(HouseholdRepository::class);
        $entries = DB::table('audit_entries')->count();
        $this->hooks->announced = [];

        $writes = [
            'updateDetails' => static fn (): mixed => $records->updateDetails($stale, new UpdateDetailsRequest(changesEmail: true, email: 'stale-'.bin2hex(random_bytes(4)).'@example.org')),
            'setLegalName' => static fn (): mixed => $records->setLegalName($stale, 'Stale Name'),
            'correctDateOfBirth' => static fn (): mixed => $records->correctDateOfBirth($stale, null),
            'changeOwnAddress' => static fn (): mixed => $signIns->changeOwnAddress($stale, 'stale-'.bin2hex(random_bytes(4)).'@example.org'),
            'changeAddressForAnother' => static fn (): mixed => $signIns->changeAddressForAnother($stale, 'stale-'.bin2hex(random_bytes(4)).'@example.org', $check),
            'recordIdCheck' => static fn (): mixed => $signIns->recordIdCheck($stale, 'Passport', ActedBy::person($adult), 'stale-'.bin2hex(random_bytes(4)).'@example.org', false),
            'recordIdCheck by' => static fn (): mixed => $signIns->recordIdCheck($adult, 'Passport', ActedBy::person($stale), 'stale-'.bin2hex(random_bytes(4)).'@example.org', false),
            'suspend' => static fn (): mixed => $suspensions->suspend($stale, 'Stale.', ActedBy::person($adult)),
            'suspend by' => static fn (): mixed => $suspensions->suspend($adult, 'Stale.', ActedBy::person($stale)),
            'reinstate' => static fn (): mixed => $suspensions->reinstate($stale, ActedBy::person($adult)),
            'guardian add' => static fn (): mixed => $guardianships->add($adult, $staleMinor),
            'guardian remove' => static fn (): mixed => $guardianships->remove($payer, $staleMinor),
            'household create' => static fn (): mixed => $households->create($stale),
            'household add' => static fn (): mixed => $households->add($household, $stale),
            'household remove' => static fn (): mixed => $households->remove($household, $stale),
            'household payer' => static fn (): mixed => $households->changePayer($household, $stale),
        ];
        foreach ($writes as $name => $write) {
            try {
                $write();
                $this->fail("{$name} wrote about a merged person.");
            } catch (RecordGone) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame($entries, DB::table('audit_entries')->count());
        $this->assertSame([], $this->hooks->announced);
        $this->assertFalse($suspensions->isSuspended($adult));
    }

    public function test_each_refusal_leaves_both_records_as_they_were(): void
    {
        $plain = $this->fixture->person();
        $other = $this->fixture->person();
        $signedIn = $this->fixture->withSignIn();
        $stranger = $this->fixture->person();
        ['payer' => $inOne] = $this->fixture->household();
        ['payer' => $inAnother] = $this->fixture->household();
        $gone = $this->fixture->person();
        $this->merger->merge($other, $gone);
        $this->hooks->announced = [];

        $this->assertRefused(RefusalCode::SameRecord, $this->merger->merge($plain, $plain));
        $this->assertRefused(RefusalCode::SignInOnRecord, $this->merger->merge($plain, $signedIn));
        $this->assertRefused(RefusalCode::UnknownReference, $this->merger->merge($plain, $signedIn, $stranger));
        $this->assertRefused(RefusalCode::UnknownReference, $this->merger->merge($signedIn, $plain, $plain));
        $this->assertRefused(RefusalCode::UnknownReference, $this->merger->merge($plain, $gone));
        $this->assertRefused(RefusalCode::UnknownReference, $this->merger->merge($plain, $other, $stranger));
        $this->assertRefused(RefusalCode::HouseholdConflict, $this->merger->merge($inOne, $inAnother));

        $this->assertSame([], $this->hooks->announced);
        $this->assertNull($this->fresh($signedIn)->merged_into_person_id);
        $this->assertNull($this->fresh($inAnother)->merged_into_person_id);
        $this->assertNotNull($this->app->make(SignInAddressRepository::class)->findForPerson($signedIn));
    }

    public function test_a_guardianship_between_the_two_or_repeated_is_removed(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->fixture->guardianAndMinor();
        $secondGuardian = $this->fixture->person(42);
        $this->app->make(GuardianshipRepository::class)->add($secondGuardian, $minor);

        $this->assertInstanceOf(Person::class, $this->merger->merge($guardian, $secondGuardian));

        $this->assertSame(1, $this->stored(Guardianship::class)->where('person_id', $minor->id)->count());
        $this->assertSame([], $this->referencesTo($secondGuardian));

        ['guardian' => $other, 'minor' => $young] = $this->fixture->guardianAndMinor();
        $this->app->make(PersonRepository::class)->correctDateOfBirth($other, null);
        $this->assertInstanceOf(Person::class, $this->merger->merge($young, $other));
        $this->assertSame(0, $this->stored(Guardianship::class)->where('person_id', $young->id)->count());
    }

    public function test_a_merge_that_fails_part_way_moves_nothing(): void
    {
        $this->app->make(PersonReferenceHolders::class)->register(static fn (): FailingReferenceHolder => new FailingReferenceHolder);
        $kept = $this->fixture->person();
        ['guardian' => $merged] = $this->fixture->guardianAndMinor();
        $before = $this->referencesTo($merged);
        $entries = DB::table('audit_entries')->count();

        try {
            $this->merger->merge($kept, $merged);
            $this->fail('The merge did not fail.');
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, $this->referencesTo($merged));
        $this->assertNull($this->fresh($merged)->merged_into_person_id);
        $this->assertSame($entries, DB::table('audit_entries')->count());
        $this->assertSame([], $this->announced(HookName::PersonMerged));
    }

    public function test_two_people_of_one_household_become_one_place_in_it(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->fixture->household();
        $this->app->make(PersonRepository::class)->correctDateOfBirth($adult, null);

        $this->assertInstanceOf(Person::class, $this->merger->merge($adult, $payer));

        $households = $this->app->make(HouseholdRepository::class);
        $stored = $this->stored(Household::class)->whereKey($household->id)->firstOrFail();
        $this->assertSame($adult->id, $stored->payer_person_id);
        $this->assertCount(2, $households->getPeople($stored));
        $this->assertSame([], $this->referencesTo($payer));
    }

    public function test_the_places_a_merged_person_has_left_move_to_the_person_kept_with_their_days(): void
    {
        ['household' => $household, 'adult' => $merged] = $this->fixture->household();
        $households = $this->app->make(HouseholdRepository::class);
        $kept = $this->fixture->person(39);
        $start = CarbonImmutable::now();
        $this->travelTo($start->addDays(2));
        $this->assertTrue($households->remove($household, $merged));

        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged));

        $this->assertSame([$household->id], array_map(static fn (Household $one): int => $one->id, $households->getForPersonOnDate($kept, $start->format('Y-m-d'))), 'The kept person was in it on the days the merged one was.');
        $this->assertNull($households->findForPerson($kept));
        $this->assertSame([], $this->referencesTo($merged));
    }

    /**
     * Every row of every table whose foreign key refers to `people` that refers to one person, as the
     * table and the row's public id, or its row key where it keeps none: whatever part made the table.
     *
     * @param  Person  $person  The person.
     * @return list<array{string, string}>
     */
    private function referencesTo(Person $person): array
    {
        $columns = DB::select(<<<'SQL'
            SELECT referring.relname AS table_name, attribute.attname AS column_name
            FROM pg_constraint foreign_key
            JOIN pg_class referring ON referring.oid = foreign_key.conrelid
            JOIN pg_class referred ON referred.oid = foreign_key.confrelid
            JOIN pg_namespace space ON space.oid = referring.relnamespace
            JOIN pg_attribute attribute ON attribute.attrelid = foreign_key.conrelid AND attribute.attnum = ANY (foreign_key.conkey)
            WHERE foreign_key.contype = 'f' AND referred.relname = 'people' AND space.nspname = current_schema()
            ORDER BY 1, 2
            SQL);
        $this->assertNotSame([], $columns);
        $rows = [];
        /** @var list<object{table_name: string, column_name: string}> $columns */
        foreach ($columns as $column) {
            // A working table, such as a part's claims, keeps no public id, so its rows are named by their row keys.
            $ids = DB::table($column->table_name)->where($column->column_name, $person->id)->pluck(Schema::hasColumn($column->table_name, 'public_id') ? 'public_id' : 'id');
            foreach ($ids as $publicId) {
                $rows[] = [$column->table_name, (string) $publicId];
            }
        }

        return $rows;
    }

    /**
     * The columns of every table whose foreign key refers to `people` that hold one person, as
     * `table.column`.
     *
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function columnsReferringTo(Person $person): array
    {
        $found = [];
        /** @var list<object{table_name: string, column_name: string}> $columns */
        $columns = DB::select(<<<'SQL'
            SELECT referring.relname AS table_name, attribute.attname AS column_name
            FROM pg_constraint foreign_key
            JOIN pg_class referring ON referring.oid = foreign_key.conrelid
            JOIN pg_class referred ON referred.oid = foreign_key.confrelid
            JOIN pg_namespace space ON space.oid = referring.relnamespace
            JOIN pg_attribute attribute ON attribute.attrelid = foreign_key.conrelid AND attribute.attnum = ANY (foreign_key.conkey)
            WHERE foreign_key.contype = 'f' AND referred.relname = 'people' AND space.nspname = current_schema()
            SQL);
        foreach ($columns as $column) {
            if (DB::table($column->table_name)->where($column->column_name, $person->id)->exists()) {
                $found[] = $column->table_name.'.'.$column->column_name;
            }
        }

        return $found;
    }

    /**
     * A second connection to the run's database, standing in for another request.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * The singular of one of the part's table names, as its record type starts.
     *
     * @param  string  $table  The table.
     */
    private function singular(string $table): string
    {
        return match ($table) {
            'people' => 'person',
            default => rtrim($table, 's'),
        };
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  Person|Refusal  $result  The answer.
     */
    private function assertRefused(RefusalCode $code, Person|Refusal $result): void
    {
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame($code, $result->code);
    }
}
