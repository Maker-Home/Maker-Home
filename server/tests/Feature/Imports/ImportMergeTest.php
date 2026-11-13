<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\People\PersonMerger;
use App\Models\Imports\ImportLink;
use App\Models\Imports\ImportRun;
use App\Models\People\Person;

/**
 * A merge moves the import's references to the person kept (docs/design.md MEM-14): their link from the
 * source and the runs that brought them up to date, so the source keeps bringing the person kept up to
 * date.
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
        $this->assertSame($kept->id, $this->stored(ImportRun::class)->whereKey($refresh->id)->sole()->person_id);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('g1', 'Quartz Renamed'));
        $again = $this->importFrom($source);
        $this->assertSame([0, 1], [$again->made_count, $again->changed_count]);
        $this->assertSame('Quartz Renamed', $this->stored(Person::class)->whereKey($kept->id)->sole()->name);
    }
}
