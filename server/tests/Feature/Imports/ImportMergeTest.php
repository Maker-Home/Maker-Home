<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\People\Households;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\StandingService;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;

/**
 * A merge moves the import's references to the person kept (docs/design.md MEM-14, MIG-3): their link
 * from the source and the runs that brought them up to date, so the source keeps bringing the person kept
 * up to date; and where both people came from one source, the older link alone brings their details.
 */
final class ImportMergeTest extends ImportsTestCase
{
    public function test_a_merge_moves_the_link_and_the_refreshes_to_the_person_kept(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('g1', 'Quartz Sample'));
        $this->importFrom($source);
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'g1')->sole();
        $merged = $this->stored(Person::class)->whereKey($link->localId())->sole();
        $refresh = $this->importFrom($source, false, $merged);
        $kept = $this->people->person();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($kept->id, $this->stored(ImportLink::class)->whereKey($link->id)->sole()->person_id);
        $this->assertSame($kept->id, $this->reread($refresh)->personId);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('g1', 'Quartz Renamed'));
        $again = $this->importFrom($source);
        $this->assertSame([0, 1], [$again->madeCount, $again->changedCount]);
        $this->assertSame('Quartz Renamed', $this->stored(Person::class)->whereKey($kept->id)->sole()->display_name);
    }

    public function test_two_records_of_one_source_merged_into_one_person_are_not_written_over_each_other(): void
    {
        $source = $this->source();
        $tail = $this->tail();
        $this->held->hold(
            $source->name(),
            self::personRecord('g7', 'Sorrel Sample', [ImportFields::EMAIL => "sorrel-{$tail}@example.org", ImportFields::PHONE => '+1 555 0100 0007']),
            self::personRecord('g8', 'Sorrel Other', [ImportFields::EMAIL => "sorrel-other-{$tail}@example.org", ImportFields::PHONE => '+1 555 0100 0008']),
        );
        $this->importFrom($source);
        $older = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'g7')->sole();
        $newer = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'g8')->sole();
        $kept = $this->stored(Person::class)->whereKey($older->localId())->sole();
        $merged = $this->stored(Person::class)->whereKey($newer->localId())->sole();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));
        $records = $this->app->make(PersonRecords::class);

        $first = $this->importFrom($source);
        $after = $this->lastEntry();
        $second = $this->importFrom($source);

        $this->assertSame([0, 0, 1, 1], [$first->madeCount, $first->changedCount, $first->unchangedCount, $first->refusedCount], 'The older record finds the person as it is; the other is refused.');
        $this->assertSame([0, 0, 1, 1], [$second->madeCount, $second->changedCount, $second->unchangedCount, $second->refusedCount]);
        $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $after)->whereIn('record_type', ['person', 'contactPoint'])->count(), 'The second run writes nothing.');
        $person = $this->stored(Person::class)->whereKey($kept->id)->sole();
        $this->assertSame('Sorrel Sample', $person->display_name);
        $this->assertSame("sorrel-{$tail}@example.org", $records->email($person)?->value);
        $this->assertSame('+1 555 0100 0007', $records->phone($person)?->value);
    }

    public function test_a_refresh_of_a_person_merged_from_two_records_keeps_both_records_memberships(): void
    {
        $source = $this->source();
        $one = $this->memberships->plan();
        $two = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $one, 'two' => $two]);
        $this->held->hold(
            $source->name(),
            self::personRecord('m7', 'Merged Sample'),
            self::personRecord('m8', 'Merged Other'),
            self::membershipRecord('m7:one', 'm7', 'one', $this->day(-60), $this->day(30)),
            self::membershipRecord('m8:two', 'm8', 'two', $this->day(-10), $this->day(40)),
        );
        $this->importFrom($source);
        $kept = $this->linkedPerson($source, 'm7');
        $merged = $this->linkedPerson($source, 'm8');
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));
        $other = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'm8:two')->sole();
        $periods = DB::table('membership_period_corrections')->count();

        $refresh = $this->importFrom($source, false, $kept);

        $this->assertSame($periods, DB::table('membership_period_corrections')->count(), 'Neither record\'s membership is ended by a refresh.');
        $this->assertSame([], array_values(array_filter($this->differencesOf($refresh), static fn (array $line): bool => str_starts_with($line[2], 'Its holder moved'))));
        $this->assertSame($other->membership_id, $this->stored(ImportLink::class)->whereKey($other->id)->sole()->membership_id);
    }

    public function test_a_merged_persons_membership_whose_record_is_gone_is_listed_and_not_ended_for_their_other_record(): void
    {
        $source = $this->source();
        $one = $this->memberships->plan();
        $two = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $one, 'two' => $two]);
        $this->held->hold(
            $source->name(),
            self::personRecord('k7', 'Kept Sample'),
            self::personRecord('k8', 'Kept Other'),
            self::membershipRecord('k7:one', 'k7', 'one', $this->day(-60), $this->day(30)),
            self::membershipRecord('k8:two', 'k8', 'two', $this->day(-10), $this->day(40)),
        );
        $this->importFrom($source);
        $kept = $this->linkedPerson($source, 'k7');
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $this->linkedPerson($source, 'k8'), $kept));
        $other = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'k8:two')->sole();
        $corrections = DB::table('membership_period_corrections')->count();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('k7', 'Kept Sample'), self::membershipRecord('k7:one', 'k7', 'one', $this->day(-60), $this->day(30)));

        $run = $this->importFrom($source);

        $this->assertSame($corrections, DB::table('membership_period_corrections')->count(), 'The gone record\'s membership is not ended for a move to another plan.');
        $this->assertSame([], array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => str_starts_with($line[2], 'Its holder moved'))));
        $gone = DB::table('import_unplaced_records')->where('import_run_id', $run->id)->where('gone', true)->where('type', 'memberships')->pluck('source_reference')->all();
        $this->assertSame(['k8:two'], $gone, 'It is listed as gone, for an admin to settle.');
        $this->assertNull($this->stored(ImportLink::class)->whereKey($other->id)->sole()->ended_at);
    }

    public function test_a_refresh_of_a_person_merged_from_two_records_keeps_the_household_the_newer_record_names(): void
    {
        $source = $this->source();
        $tail = $this->tail();
        $family = $this->memberships->plan(3);
        $this->mapPlans($source, ['fam' => $family]);
        $this->held->hold(
            $source->name(),
            self::personRecord('r7', 'Refreshed Sample', [ImportFields::EMAIL => "r7-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => null, ImportFields::HOUSEHOLD_PAYER => false]),
            self::personRecord('r8', 'Refreshed Other', [ImportFields::EMAIL => "r8-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => null, ImportFields::HOUSEHOLD_PAYER => false]),
        );
        $this->importFrom($source);
        $kept = $this->linkedPerson($source, 'r7');
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $this->linkedPerson($source, 'r8'), $kept));
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            self::personRecord('r7', 'Refreshed Sample', [ImportFields::EMAIL => "r7-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => null, ImportFields::HOUSEHOLD_PAYER => false]),
            self::personRecord('r8', 'Refreshed Other', [ImportFields::EMAIL => "r8-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => 'rb', ImportFields::HOUSEHOLD_PAYER => true]),
            self::membershipRecord('r8:fam', 'r8', 'fam', $this->day(-20), $this->day(40)),
        );
        $this->importFrom($source);
        $households = $this->app->make(Households::class);
        $household = $households->of($kept);
        $this->assertNotNull($household);
        $membershipLink = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'r8:fam')->sole();

        $this->importFrom($source, false, $kept);

        $this->assertSame($household->id, $households->of($kept)?->id, 'The refresh reads both records, and the newer one names the household.');
        $this->assertSame([$membershipLink->membership_id, null], [$this->stored(ImportLink::class)->whereKey($membershipLink->id)->sole()->membership_id, $this->stored(ImportLink::class)->whereKey($membershipLink->id)->sole()->ended_at]);
        $this->assertSame($household->id, $this->stored(Membership::class)->whereKey($membershipLink->membership_id)->sole()->household_id);
    }

    public function test_a_person_merged_from_two_records_follows_the_household_whichever_of_them_names_one(): void
    {
        $source = $this->source();
        $tail = $this->tail();
        $this->held->hold(
            $source->name(),
            self::personRecord('h7', 'Bundled Sample', [ImportFields::EMAIL => "h7-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => null, ImportFields::HOUSEHOLD_PAYER => false]),
            self::personRecord('h8', 'Bundled Other', [ImportFields::EMAIL => "h8-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => null, ImportFields::HOUSEHOLD_PAYER => false]),
        );
        $this->importFrom($source);
        $kept = $this->linkedPerson($source, 'h7');
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $this->linkedPerson($source, 'h8'), $kept));
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            self::personRecord('h7', 'Bundled Sample', [ImportFields::EMAIL => "h7-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => null, ImportFields::HOUSEHOLD_PAYER => false]),
            self::personRecord('h8', 'Bundled Other', [ImportFields::EMAIL => "h8-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => 'hb', ImportFields::HOUSEHOLD_PAYER => true]),
        );

        $this->importFrom($source);

        $household = $this->app->make(Households::class)->of($kept);
        $this->assertNotNull($household, 'The newer record names a household, so the person joins it.');
        $this->assertSame($household->id, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'hb')->sole()->household_id);
    }

    public function test_settling_a_merged_members_gone_record_leaves_the_household_their_other_record_names(): void
    {
        $this->settleTheGoneRecordOfAMergedPersonInAHousehold(false);
    }

    public function test_settling_a_merged_payers_gone_record_leaves_the_household_their_other_record_names(): void
    {
        $this->settleTheGoneRecordOfAMergedPersonInAHousehold(true);
    }

    /**
     * A person merged from records k7 and k8 is in a household through k8; k7 is gone at the source and
     * settled. Their place, k8's link to the household's membership and their standing tomorrow are as
     * they were, and the gone line says nothing of the household.
     *
     * @param  bool  $pays  Whether the merged person pays for the household.
     */
    private function settleTheGoneRecordOfAMergedPersonInAHousehold(bool $pays): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
        $tail = $this->tail();
        $this->mapPlans($source, ['fam' => $this->memberships->plan(3)]);
        $person = fn (string $id, ?string $group, bool $payer): ImportedRecord => self::personRecord($id, 'Sample '.$id, [ImportFields::EMAIL => "{$id}-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => $group, ImportFields::HOUSEHOLD_PAYER => $payer]);
        $this->held->hold($source->name(), $person('k7', null, false), $person('k8', null, false));
        $this->importFrom($source);
        $kept = $this->linkedPerson($source, 'k7');
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $this->linkedPerson($source, 'k8'), $kept));
        $given = [
            $person('k8', 'hk', $pays), $person('p9', 'hk', ! $pays),
            self::membershipRecord('k8:fam', 'k8', 'fam', $this->day(-30), $this->day(30)),
            self::membershipRecord('p9:fam', 'p9', 'fam', $this->day(-30), $this->day(30)),
        ];
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $person('k7', null, false), ...$given);
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$given);
        $gone = $this->importFrom($source);
        $households = $this->app->make(Households::class);
        $standings = $this->app->make(StandingService::class);
        $household = $households->of($kept);
        $this->assertNotNull($household);
        $membershipLink = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'k8:fam')->sole();
        $membership = $standings->personOn($kept, $this->day(1))->membership?->id;
        $this->assertNotNull($membership);
        $line = DB::table('import_unplaced_records')->where('import_run_id', $gone->id)->where('gone', true)->where('source_reference', 'k7')->sole();
        $this->assertSame('The source no longer gives it; the import ends nothing here for it, so it waits for an admin to settle.', $line->reason, 'Their other record keeps them in the household, so the line says nothing of it.');

        $this->callOperation('POST', '/api/v1/importRuns/settleGoneRecord', ['pluginId' => $source->id->value, 'type' => 'people', 'sourceReference' => 'k7'], $as)->assertStatus(204);

        $this->assertSame($household->id, $households->of($kept)?->id, 'Their place is as it was.');
        $this->assertSame($pays ? $kept->id : $this->linkedPerson($source, 'p9')->id, $households->payer($household)->id);
        $this->assertNull($this->stored(ImportLink::class)->whereKey($membershipLink->id)->sole()->ended_at, 'Their other record still leads to the household\'s membership.');
        $this->assertSame($membership, $standings->personOn($kept, $this->day(1))->membership?->id, 'And tomorrow they stand through it as before.');
    }

    /**
     * The person a source's record of people is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $outsideId  The source's id.
     */
    private function linkedPerson(InstalledPlugin $source, string $outsideId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', 'person')->where('source_reference', $outsideId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }

    /**
     * The key of the newest audit entry, or 0 for none.
     */
    private function lastEntry(): int
    {
        return (int) DB::table('audit_entries')->max('id');
    }
}
