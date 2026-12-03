<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Enums\Scheduling\JobParameterType;
use App\Jobs\Imports\MirrorImport;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Support\Audit\Actor;
use App\Support\Imports\ImportRunRecord;
use App\Support\Refusal;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;

/**
 * The mirror as a job a person schedules (docs/design.md MIG-6, MIG-29, OPS-12, AUD-4): it declares its
 * source and whether it is a dry run, a dry run unless told otherwise; it starts a run on a schedule,
 * with nobody as its starter, and works it in the tick; what it writes is audited for the person who
 * scheduled it; run twice it changes nothing the second time; while another run of its source is in
 * progress it does nothing; and a source gone or a run that failed fails the tick.
 */
final class MirrorImportTest extends ImportsTestCase
{
    public function test_it_is_schedulable_with_a_source_and_is_a_dry_run_unless_told_otherwise(): void
    {
        $jobs = $this->app->make(SchedulableJobs::class);

        $this->assertSame(MirrorImport::class, $jobs->find('imports.mirror'));
        $this->assertSame([['pluginId', JobParameterType::String, true], ['dryRun', JobParameterType::Boolean, false]], array_map(static fn (JobParameter $parameter): array => [$parameter->name, $parameter->type, $parameter->required], MirrorImport::parameters()));
        $made = $jobs->make('imports.mirror', ['pluginId' => $this->ids->next()->value]);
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

        $runs = $this->runsOf($source->recordId);
        $this->assertCount(2, $runs);
        $this->assertSame([ImportRunState::Finished, ImportRunState::Finished], [$runs[0]->state, $runs[1]->state]);
        $this->assertSame([2, 0], [$runs[0]->madeCount, $runs[1]->madeCount]);
        $this->assertSame(2, $runs[1]->unchangedCount);
        $this->assertNull($runs[0]->startedByPerson, 'A run on a schedule has nobody as its starter.');
        $this->assertSame([ImportRunType::Full, ImportRunType::Full], [$runs[0]->type, $runs[1]->type], 'The mirror\'s run is a full run.');
        $this->assertSame(2, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->count());
    }

    public function test_what_a_scheduled_run_writes_is_audited_for_the_person_who_scheduled_it(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('v1', 'Vetch Sample'));
        $scheduler = $this->ids->next()->value;
        $tick = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, forPersonId: $scheduler, cause: 'scheduledJob:mirror');

        $this->actors->actingAs($tick, fn (): mixed => $this->app->call([MirrorImport::fromArguments(new JobArguments(['pluginId' => $source->id->value, 'dryRun' => false])), 'handle']));

        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->sole();
        $made = $this->stored(Person::class)->whereKey($link->localId())->sole();
        $entry = DB::table('audit_entries')->where('record_type', 'person')->where('record_public_id', $made->public_id)->orderBy('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['import', $scheduler], [$entry->actor_origin, $entry->for_person_id]);
    }

    public function test_it_does_nothing_while_another_run_of_its_source_is_in_progress(): void
    {
        $source = $this->source();
        $waiting = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $waiting);

        $this->app->make(Dispatcher::class)->dispatchNow(new MirrorImport($source->id->value, false));

        $this->assertCount(1, $this->runsOf($source->recordId));
        $this->assertSame(ImportRunState::Waiting, $this->reread($waiting)->state);
    }

    public function test_a_run_that_failed_or_a_source_gone_fails_the_tick(): void
    {
        $source = $this->source();
        $this->held->refuse($source->name(), new Refusal(RefusalCode::Unavailable, 'The field map is not set, so nothing is read.', 'Not set.'));
        $bus = $this->app->make(Dispatcher::class);

        try {
            $bus->dispatchNow(new MirrorImport($source->id->value, true));
            $this->fail('A tick whose run failed reported success.');
        } catch (\RuntimeException $failed) {
            $this->assertSame('The mirror\'s run failed: The source refused a read: The field map is not set, so nothing is read.', $failed->getMessage());
        }
        $this->assertSame(ImportRunState::Failed, $this->runsOf($source->recordId)[0]->state);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The mirror names no installed plugin.');
        $bus->dispatchNow(new MirrorImport($this->ids->next()->value, true));
    }

    /**
     * Every run of a source, the oldest first.
     *
     * @param  ?int  $pluginId  The source's plugin record.
     * @return list<ImportRunRecord>
     */
    private function runsOf(?int $pluginId): array
    {
        $runs = [];
        foreach (DB::table('import_runs')->where('plugin_id', $pluginId)->orderBy('id')->pluck('public_id') as $publicId) {
            $run = $this->runs()->find((string) $publicId);
            $this->assertNotNull($run);
            $runs[] = $run;
        }

        return $runs;
    }
}
