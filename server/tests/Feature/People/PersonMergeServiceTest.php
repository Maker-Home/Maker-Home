<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Guardianships;
use App\Contracts\People\Households;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\ContactPoint;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\People\DetailsChange;
use App\Support\People\PersonReferenceHolders;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\People\FailingReferenceHolder;

/**
 * A merge moves every reference to the merged person to the one kept, in one transaction, with an
 * audit entry for each, keeps exactly one sign-in, and leaves the merged record standing no longer
 * (docs/design.md MEM-14).
 */
final class PersonMergeServiceTest extends PeopleTestCase
{
    private PersonMerger $merger;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->merger = $this->app->make(PersonMerger::class);
    }

    public function test_a_merge_leaves_no_reference_to_the_merged_person_and_an_entry_for_each_move(): void
    {
        $kept = $this->fixture->person();
        ['household' => $household, 'payer' => $merged, 'minor' => $minor] = $this->fixture->household();
        $this->app->make(SignInAddresses::class)->changeOwn($merged, 'merged-'.bin2hex(random_bytes(4)).'@example.org');
        $this->app->make(Suspensions::class)->suspend($this->fixture->person(), 'Suspended by the merged person.', $merged);
        $this->app->make(SignInAddresses::class)->recordIdSeen($this->fixture->person(), 'Passport', $merged);
        $earlier = $this->fixture->person();
        $this->assertInstanceOf(Person::class, $this->merger->merge($merged, $earlier, $merged));
        $before = $this->referencesTo($merged);
        $this->assertCount(10, $before);
        $sequence = (int) DB::table('audit_entries')->max('sequence');
        $this->hooks->announced = [];

        $answer = $this->merger->merge($kept, $merged, $merged);

        $this->assertSame($kept->id, $answer instanceof Person ? $answer->id : null);
        $this->assertSame([], $this->referencesTo($merged));
        foreach ($before as [$table, $publicId]) {
            $kind = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $this->singular($table)))));
            $moves = DB::table('audit_entries')->where('sequence', '>', $sequence)->where('record_kind', $kind)
                ->where('record_public_id', $publicId)->where('action', 'updated')->count();
            $this->assertSame(1, $moves, "{$table} {$publicId}");
        }
        $this->assertSame($kept->id, $this->fresh($merged)->merged_into_person_id);
        $this->assertSame($kept->id, $this->fresh($earlier)->merged_into_person_id);
        $this->assertNull($this->app->make(PersonRecords::class)->find($merged->public_id));
        $this->assertSame($kept->id, $this->app->make(Households::class)->payer($this->stored(Household::class)->whereKey($household->id)->firstOrFail())->id);
        $this->assertSame([$minor->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(Guardianships::class)->youngPeopleOf($kept)));
        $this->assertSame([[
            'personId' => $kept->public_id,
            'mergedPersonId' => $merged->public_id,
            'signInAddressChangeId' => null,
        ]], $this->announced(HookName::PersonMerged));
    }

    public function test_exactly_the_chosen_sign_in_is_kept_and_the_other_address_stays_to_be_told(): void
    {
        $kept = $this->fixture->withSignIn();
        $merged = $this->fixture->withSignIn();
        $signIns = $this->app->make(SignInAddresses::class);
        $keptAddress = $signIns->of($kept);
        $mergedAddress = $signIns->of($merged);

        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged, $merged));

        $this->assertSame($mergedAddress?->id, $signIns->of($kept)?->id);
        $released = $this->stored(ContactPoint::class)->whereKey($keptAddress?->id)->firstOrFail();
        $this->assertFalse($released->for_sign_in);
        $this->assertSame($kept->id, $released->person_id);
        $this->assertSame(1, $this->stored(ContactPoint::class)->where('person_id', $kept->id)->where('for_sign_in', true)->count());
        $this->assertSame(1, $this->stored(ContactPoint::class)->where('person_id', $kept->id)->where('for_messages', true)->where('kind', 'email')->count());
        $change = $signIns->findChange((string) $this->announced(HookName::PersonMerged)[0]['signInAddressChangeId']);
        $this->assertSame($kept->id, $change?->person_id);
        $this->assertSame($keptAddress?->value, $change->previous_address);
        $this->assertSame($mergedAddress?->value, $change->address);

        $records = $this->app->make(PersonRecords::class);
        $records->changeDetails($kept, new DetailsChange(changesEmail: true, email: 'later-'.bin2hex(random_bytes(4)).'@example.org'));
        $records->changeDetails($kept, new DetailsChange(changesEmail: true));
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
        $this->assertTrue($this->app->make(Households::class)->add($household, $merged));
        $signIns = $this->app->make(SignInAddresses::class);
        $check = $signIns->recordIdSeen($merged, 'Passport', $adult);
        $staleMinor = $this->fresh($minor);
        $stale = $this->fresh($merged);
        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged));
        $this->assertInstanceOf(Person::class, $this->merger->merge($guardian, $minor));
        $records = $this->app->make(PersonRecords::class);
        $suspensions = $this->app->make(Suspensions::class);
        $guardianships = $this->app->make(Guardianships::class);
        $households = $this->app->make(Households::class);
        $entries = DB::table('audit_entries')->count();
        $this->hooks->announced = [];

        $writes = [
            'changeDetails' => static fn (): mixed => $records->changeDetails($stale, new DetailsChange(changesEmail: true, email: 'stale-'.bin2hex(random_bytes(4)).'@example.org')),
            'correctName' => static fn (): mixed => $records->correctName($stale, 'Stale Name'),
            'correctDateOfBirth' => static fn (): mixed => $records->correctDateOfBirth($stale, null),
            'changeOwn' => static fn (): mixed => $signIns->changeOwn($stale, 'stale-'.bin2hex(random_bytes(4)).'@example.org'),
            'changeForAnother' => static fn (): mixed => $signIns->changeForAnother($stale, 'stale-'.bin2hex(random_bytes(4)).'@example.org', $check),
            'recordIdSeen' => static fn (): mixed => $signIns->recordIdSeen($stale, 'Passport', $adult),
            'recordIdSeen by' => static fn (): mixed => $signIns->recordIdSeen($adult, 'Passport', $stale),
            'suspend' => static fn (): mixed => $suspensions->suspend($stale, 'Stale.', $adult),
            'suspend by' => static fn (): mixed => $suspensions->suspend($adult, 'Stale.', $stale),
            'reinstate' => static fn (): mixed => $suspensions->reinstate($stale, $adult),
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
        $this->assertNotNull($this->app->make(SignInAddresses::class)->of($signedIn));
    }

    public function test_a_guardianship_between_the_two_or_repeated_is_removed(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->fixture->guardianAndMinor();
        $secondGuardian = $this->fixture->person(40);
        $this->app->make(Guardianships::class)->add($secondGuardian, $minor);

        $this->assertInstanceOf(Person::class, $this->merger->merge($guardian, $secondGuardian));

        $this->assertSame(1, $this->stored(Guardianship::class)->where('person_id', $minor->id)->count());
        $this->assertSame([], $this->referencesTo($secondGuardian));

        ['guardian' => $other, 'minor' => $young] = $this->fixture->guardianAndMinor();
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

        $this->assertInstanceOf(Person::class, $this->merger->merge($adult, $payer));

        $households = $this->app->make(Households::class);
        $stored = $this->stored(Household::class)->whereKey($household->id)->firstOrFail();
        $this->assertSame($adult->id, $stored->payer_person_id);
        $this->assertCount(2, $households->people($stored));
        $this->assertSame([], $this->referencesTo($payer));
    }

    public function test_the_places_a_merged_person_has_left_move_to_the_person_kept_with_their_days(): void
    {
        ['household' => $household, 'adult' => $merged] = $this->fixture->household();
        $households = $this->app->make(Households::class);
        $kept = $this->fixture->person();
        $start = CarbonImmutable::now();
        $this->travelTo($start->addDays(2));
        $this->assertTrue($households->remove($household, $merged));

        $this->assertInstanceOf(Person::class, $this->merger->merge($kept, $merged));

        $this->assertSame([$household->id], array_map(static fn (Household $one): int => $one->id, $households->householdsOn($kept, $start->format('Y-m-d'))), 'The kept person was in it on the days the merged one was.');
        $this->assertNull($households->of($kept));
        $this->assertSame([], $this->referencesTo($merged));
    }

    /**
     * Every row of every table whose foreign key refers to `people` that refers to one person, as the
     * table and the row's public id: whatever part made the table.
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
            $ids = DB::table($column->table_name)->where($column->column_name, $person->id)->pluck('public_id');
            foreach ($ids as $publicId) {
                $rows[] = [$column->table_name, (string) $publicId];
            }
        }

        return $rows;
    }

    /**
     * The singular of one of the part's table names, as its record kind starts.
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
     * @param  Person|Refusal  $answer  The answer.
     */
    private function assertRefused(RefusalCode $code, Person|Refusal $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($code, $answer->code);
    }
}
