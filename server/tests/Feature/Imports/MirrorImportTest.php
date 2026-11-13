<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\Imports\ImportRunState;
use App\Enums\Scheduling\JobParameterType;
use App\Jobs\Imports\MirrorImport;
use App\Models\Imports\ImportLink;
use App\Models\Imports\ImportRun;
use App\Support\Refusal;
use App\Support\Scheduling\JobParameter;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * The mirror as a job a person schedules (docs/design.md MIG-6, MIG-29, OPS-12): it declares its
 * source and whether it is a dry run, a dry run unless told otherwise; it starts a run on a schedule,
 * with nobody as its starter, and works it in the tick; run twice it changes nothing the second time;
 * and while another run of its source is in progress it does nothing.
 */
final class MirrorImportTest extends ImportsTestCase
{
    public function test_it_is_schedulable_with_a_source_and_is_a_dry_run_unless_told_otherwise(): void
    {
        $jobs = $this->app->make(SchedulableJobs::class);

        $this->assertSame(MirrorImport::class, $jobs->find('imports.mirror'));
        $this->assertSame([['providerId', JobParameterType::String, true], ['dryRun', JobParameterType::Boolean, false]], array_map(static fn (JobParameter $parameter): array => [$parameter->name, $parameter->type, $parameter->required], MirrorImport::parameters()));
        $made = $jobs->make('imports.mirror', ['providerId' => $this->ids->next()->value]);
        $this->assertInstanceOf(MirrorImport::class, $made);
        $this->assertTrue($made->dryRun);
        $this->assertInstanceOf(Refusal::class, $jobs->make('imports.mirror', []));
    }

    public function test_it_runs_on_a_schedule_and_run_twice_changes_nothing_the_second_time(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('y1', 'Opal Sample'), self::personRecord('y2', 'Pine Sample'));
        $bus = $this->app->make(Dispatcher::class);

        $bus->dispatchNow(new MirrorImport($source->id->value, false));
        $bus->dispatchNow(new MirrorImport($source->id->value, false));

        /** @var list<ImportRun> $runs */
        $runs = array_values($this->stored(ImportRun::class)->where('provider_id', $source->recordId)->orderBy('id')->get()->all());
        $this->assertCount(2, $runs);
        $this->assertSame([ImportRunState::Finished, ImportRunState::Finished], [$runs[0]->state, $runs[1]->state]);
        $this->assertSame([2, 0], [$runs[0]->made_count, $runs[1]->made_count]);
        $this->assertSame(2, $runs[1]->unchanged_count);
        $this->assertNull($runs[0]->started_by_person, 'A run on a schedule has nobody as its starter.');
        $this->assertSame(2, $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->count());
    }

    public function test_it_does_nothing_while_another_run_of_its_source_is_in_progress(): void
    {
        $source = $this->source();
        $waiting = $this->runs()->start($source, true, null, null, false);
        $this->assertInstanceOf(ImportRun::class, $waiting);

        $this->app->make(Dispatcher::class)->dispatchNow(new MirrorImport($source->id->value, false));

        $this->assertSame(1, $this->stored(ImportRun::class)->where('provider_id', $source->recordId)->count());
        $this->assertSame(ImportRunState::Waiting, $this->stored(ImportRun::class)->whereKey($waiting->id)->sole()->state);
    }
}
