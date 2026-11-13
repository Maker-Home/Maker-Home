<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Support\Imports\ImportFields;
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
        $link = $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('source_reference', 'g1')->sole();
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
        $this->assertSame('Quartz Renamed', $this->stored(Person::class)->whereKey($kept->id)->sole()->name);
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
        $older = $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('source_reference', 'g7')->sole();
        $newer = $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('source_reference', 'g8')->sole();
        $kept = $this->stored(Person::class)->whereKey($older->localId())->sole();
        $merged = $this->stored(Person::class)->whereKey($newer->localId())->sole();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $records = $this->app->make(PersonRecords::class);

        $first = $this->importFrom($source);
        $after = $this->lastEntry();
        $second = $this->importFrom($source);

        $this->assertSame([0, 0, 1, 1], [$first->madeCount, $first->changedCount, $first->unchangedCount, $first->refusedCount], 'The older record finds the person as it is; the other is refused.');
        $this->assertSame([0, 0, 1, 1], [$second->madeCount, $second->changedCount, $second->unchangedCount, $second->refusedCount]);
        $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $after)->whereIn('record_kind', ['person', 'contactPoint'])->count(), 'The second run writes nothing.');
        $person = $this->stored(Person::class)->whereKey($kept->id)->sole();
        $this->assertSame('Sorrel Sample', $person->name);
        $this->assertSame("sorrel-{$tail}@example.org", $records->email($person)?->value);
        $this->assertSame('+1 555 0100 0007', $records->phone($person)?->value);
    }

    /**
     * The key of the newest audit entry, or 0 for none.
     */
    private function lastEntry(): int
    {
        return (int) DB::table('audit_entries')->max('id');
    }
}
