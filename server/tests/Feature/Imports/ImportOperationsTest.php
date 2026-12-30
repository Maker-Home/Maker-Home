<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Integrations\PluginState;
use App\Jobs\Imports\RunImport;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Imports\ImportEngine;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportTally;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/** The five operations of the imports tag, each through the whole API layer (MIG-2, MIG-3, MIG-29). */
final class ImportOperationsTest extends ImportsTestCase
{
    /** The fields of a run, in order. */
    private const array RUN_FIELDS = ['id', 'etag', 'pluginId', 'dryRun', 'personId', 'state', 'startedByPersonId', 'startedAt', 'finishedAt', 'unplacedCount', 'possibleDuplicateCount', 'failure', 'madeCount', 'changedCount', 'unchangedCount', 'refusedCount', 'settledCount', 'startedByIntegrationKey', 'type', 'changedSince'];

    public function test_a_run_whose_starter_is_merged_afterwards_names_the_person_kept(): void
    {
        $source = $this->source();
        [$starterId, $starter] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate]);
        [, $reader] = $this->signedIn([Permission::SystemImportRunView]);
        $runId = (string) $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], $starter)->assertStatus(202)->json('id');
        $kept = $this->people->person();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $this->stored(Person::class)->where('public_id', $starterId->value)->sole()));
        $read = $this->callOperation('GET', '/api/v1/importRuns/'.$runId, headers: $reader);
        $listed = $this->callOperation('GET', '/api/v1/importRuns?pluginId='.$source->id->value, headers: $reader);

        $read->assertStatus(200)->assertJsonPath('startedByPersonId', $kept->public_id);
        $listed->assertStatus(200);
        $this->assertSame([$kept->public_id], array_column(array_filter((array) $listed->json('items'), static fn (mixed $run): bool => is_array($run) && $run['id'] === $runId), 'startedByPersonId'));
    }

    public function test_a_run_is_started_as_a_dry_run_by_default_handed_to_a_worker_and_answered_as_declared(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunView]);
        $this->held->hold($source->name(), self::personRecord('o1', 'Kelp Sample'), self::personRecord('o2', ''));
        $jobs = $this->rows('jobs');

        $response = $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], $as);

        $response->assertStatus(202);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(self::RUN_FIELDS, array_keys((array) $response->json()));
        $response->assertJsonPath('pluginId', $source->id->value)->assertJsonPath('dryRun', true)->assertJsonPath('state', 'waiting')
            ->assertJsonPath('startedByPersonId', $adminId->value)->assertJsonPath('personId', null)->assertJsonPath('startedAt', null)
            ->assertJsonPath('type', 'full')->assertJsonPath('changedSince', null);
        $this->assertSame($jobs + 1, $this->rows('jobs'), 'The run is pushed to the job queue with it.');
        $runId = (string) $response->json('id');
        $job = unserialize((string) json_decode((string) DB::table('jobs')->orderByDesc('id')->value('payload'), true)['data']['command']);
        $this->assertInstanceOf(RunImport::class, $job);
        $this->assertSame($runId, $job->importRunId);

        $this->app->call([$job, 'handle']);
        $read = $this->callOperation('GET', '/api/v1/importRuns/'.$runId, headers: $as);

        $read->assertStatus(200)->assertJsonPath('state', 'finished')->assertJsonPath('unplacedCount', 1)->assertJsonPath('possibleDuplicateCount', 0)
            ->assertJsonPath('failure', null)->assertJsonPath('madeCount', 1)->assertJsonPath('changedCount', 0)->assertJsonPath('unchangedCount', 0)->assertJsonPath('refusedCount', 0);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $rows = $this->callOperation('GET', '/api/v1/importRuns/'.$runId.'/comparisonRows?limit=1', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([['measure' => 'people', 'source' => 2, 'here' => 1]], array_map(static fn (array $row): array => ApiTestCase::withoutTags($row), (array) $rows->json('items')), 'The comparison is its own list, in its order.');
        $this->assertNotNull($rows->json('nextCursor'));
        $this->assertSame($rows->json('items.0.measure'), $this->callOperation('GET', '/api/v1/importRuns/'.$runId.'?include=comparison', headers: $as)->assertStatus(200)->json('included.comparison.items.0.measure'), 'The read gives the first page.');
        $this->callOperation('GET', '/api/v1/importRuns/'.$runId.'/comparisonRows', headers: $this->signedIn()[1])->assertStatus(403);
        $this->assertSame(0, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->count(), 'A dry run writes nothing.');

        $real = $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value, 'dryRun' => false], $as);
        $real->assertStatus(202)->assertJsonPath('dryRun', false);
    }

    public function test_starting_refuses_an_undeclared_field_a_source_not_in_use_and_a_second_run_at_once(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate]);
        $runs = $this->rows('import_runs');

        $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value, 'personId' => $this->ids->next()->value], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value, 'dryRun' => 'no'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['dryRun']]]);
        $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $this->ids->next()->value], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['pluginId']]]);
        $this->assertSame($runs, $this->rows('import_runs'));

        $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], $as)->assertStatus(202);
        $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'runInProgress');
        $this->assertSame($runs + 1, $this->rows('import_runs'));
    }

    public function test_the_runs_are_listed_newest_first_by_source_and_by_state_and_paged(): void
    {
        $source = $this->source();
        $other = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportRunView]);
        $first = $this->importFrom($source, true);
        $second = $this->importFrom($source, true);
        $this->importFrom($other, true);
        $waiting = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $waiting);

        $page = $this->callOperation('GET', '/api/v1/importRuns?pluginId='.$source->id->value.'&state=finished&limit=1', headers: $as);

        $page->assertStatus(200);
        $this->assertSame('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys((array) $page->json()));
        $page->assertJsonPath('items.0.id', $second->publicId->value);
        $this->assertSame(self::RUN_FIELDS, array_keys((array) $page->json('items.0')));
        $next = $this->callOperation('GET', '/api/v1/importRuns?pluginId='.$source->id->value.'&state=finished&limit=1&cursor='.urlencode((string) $page->json('nextCursor')), headers: $as);
        $next->assertStatus(200)->assertJsonPath('items.0.id', $first->publicId->value)->assertJsonCount(1, 'items');
        $waitingOnly = $this->callOperation('GET', '/api/v1/importRuns?pluginId='.$source->id->value.'&state=waiting', headers: $as);
        $waitingOnly->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.state', ImportRunState::Waiting->value);

        $this->callOperation('GET', '/api/v1/importRuns?state=done', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperation('GET', '/api/v1/importRuns?type=people', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->callOperation('GET', '/api/v1/importRuns?cursor=not-one', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_the_runs_are_filtered_by_type_in_the_list_and_in_a_runs_place(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportRunView]);
        $second = $this->importFrom($source, true);
        $full = $this->importFrom($source);
        $incremental = $this->app->make(ImportEngine::class)->runNow($source, false, null, null, ImportRunType::Incremental);
        $this->assertInstanceOf(ImportRunRecord::class, $incremental);
        $byType = $this->callOperation('GET', '/api/v1/importRuns?pluginId='.$source->id->value.'&type=incremental', headers: $as);
        $byType->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $incremental->publicId->value)->assertJsonPath('items.0.type', 'incremental');
        $this->callOperation('GET', '/api/v1/importRuns/'.$full->publicId->value.'/neighbors?pluginId='.$source->id->value.'&type=full', headers: $as)
            ->assertStatus(200)->assertJsonPath('inList', true)->assertJsonPath('previous', null)->assertJsonPath('next.id', $second->publicId->value);
        $this->callOperation('GET', '/api/v1/importRuns/'.$full->publicId->value.'/neighbors?pluginId='.$source->id->value.'&type=incremental', headers: $as)
            ->assertStatus(200)->assertJsonPath('inList', false);

    }

    public function test_a_run_and_what_it_could_not_place_are_read_and_an_unknown_run_is_not_found(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportRunView]);
        $this->askTheDoubleForAuthorization();
        $this->held->hold($source->name(), self::personRecord('u1', ''), self::personRecord('u2', 'Lark Sample', [ImportFields::DATE_OF_BIRTH => 'the thirty-first']), self::personRecord('u3', 'Moss Sample'));
        $run = $this->importFrom($source, true);

        $read = $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value, headers: $as);
        $first = $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords?limit=1', headers: $as);

        $read->assertStatus(200)->assertJsonPath('id', $run->publicId->value)->assertJsonPath('unplacedCount', 2)->assertJsonPath('dryRun', true);
        $first->assertStatus(200)->assertJsonPath('items.0', ['type' => 'people', 'sourceReference' => 'u1', 'reason' => 'They have no name at the source, so their record is not brought.', 'name' => null, 'at' => null, 'recordType' => null, 'record' => null, 'person' => null, 'differences' => [], 'step' => "Correct their record at {$source->name()}; the next run reads it again", 'stepAt' => 'source', 'sourceUrl' => null, 'settled' => false, 'linkable' => false]);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $second = $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords?cursor='.urlencode((string) $first->json('nextCursor')), headers: $as);
        $second->assertStatus(200)->assertJsonPath('items.0.reason', 'Their day of birth at the source is not a day, so their record is not brought.')->assertJsonPath('items.0.name', 'Lark Sample')->assertJsonPath('nextCursor', null);

        $unknown = $this->ids->next()->value;
        $this->callOperation('GET', '/api/v1/importRuns/'.$unknown, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/importRuns/'.$unknown.'/unplacedRecords', headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'?fields=all', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['fields']]]);
        $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords?type=people', headers: $as)->assertStatus(400);
    }

    public function test_a_line_about_a_person_here_names_them_by_the_person_alone(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportRunView]);
        $this->held->hold($source->name(), self::personRecord('g1', 'Gone Sample'), self::personRecord('g2', 'Kept Sample'));
        $this->importFrom($source);
        $gone = $this->stored(Person::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'g1')->sole()->localId())->sole();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('g2', 'Kept Sample'));
        $run = $this->importFrom($source);

        $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200)->assertJsonPath('items.0.sourceReference', 'g1')
            ->assertJsonPath('items.0.recordType', 'person')->assertJsonPath('items.0.person.id', $gone->public_id)->assertJsonPath('items.0.person.name', $gone->display_name)
            ->assertJsonPath('items.0.record', null)->assertJsonPath('items.0.name', null)->assertJsonPath('items.0.step', 'Nothing to do');
    }

    public function test_a_line_written_with_nothing_beside_its_reason_reads_back_with_nothing_more(): void
    {
        $source = $this->source();
        $runs = $this->runs();
        $running = $runs->start($source, true, null, null, false);
        $this->assertInstanceOf(ImportRunRecord::class, $running);
        $tally = new ImportTally;
        $tally->difference('people', 'x1', 'A line of no more than its reason.');

        $run = $runs->finish($running, $tally, [], null);

        $this->assertEquals(new UnplacedEntry('people', 'x1', 'A line of no more than its reason.'), $this->entryOf($run, 'people', 'x1'));
    }

    public function test_a_dry_runs_line_names_no_record_the_run_undid(): void
    {
        $source = $this->source(['readsPlans']);
        $this->held->hold($source->name(), new ImportedRecord(ImportType::Plans, 'lv-dry', [
            ImportFields::NAME => 'Dry '.$this->tail(),
            ImportFields::PLAN_PRICE => 2000,
            ImportFields::CURRENCY => 'USD',
            ImportFields::PLAN_TERM => ImportFields::TERM_MONTHLY,
            ImportFields::PLAN_TERM_ASSUMED => false,
            ImportFields::PLAN_RENEWS_FROM_JOIN => true,
            ImportFields::PEOPLE_COVERED => 1,
            ImportFields::NEEDS_APPROVAL => false,
        ]));

        $dry = $this->importFrom($source, true);
        $real = $this->importFrom($source);

        $this->assertSame([null, null], [$this->entryOf($dry, 'plans', 'lv-dry')->recordType, $this->entryOf($dry, 'plans', 'lv-dry')->record], 'The plan a dry run made was undone with it.');
        $this->assertSame(PluginReferenceType::Plan, $this->entryOf($real, 'plans', 'lv-dry')->recordType, 'A real run names the plan it made.');
        $this->assertNotNull($this->entryOf($real, 'plans', 'lv-dry')->record);
    }

    public function test_a_lines_address_at_the_source_is_given_where_its_plugin_declares_it_and_none_where_it_declares_none_or_is_off(): void
    {
        [, $as] = $this->signedIn([Permission::SystemImportRunView]);
        $linking = $this->source(['linksRecords']);
        $plain = $this->source();
        $read = function (InstalledPlugin $source) use ($as): mixed {
            $this->held->linkRecords($source->name(), 'https://source.example/admin/{type}/{id}');
            $this->held->hold($source->name(), self::personRecord('u1', ''));
            $run = $this->importFrom($source, true);

            return fn (): mixed => $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200)->json('items.0.sourceUrl');
        };
        $linked = $read($linking);
        $unlinked = $read($plain);

        $this->assertSame('https://source.example/admin/people/u1', $linked());
        $this->assertNull($unlinked(), 'A plugin that declares no address gives none.');
        $administration = $this->app->make(PluginAdministration::class);
        $off = $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($linking, PluginState::Off)));
        $this->assertInstanceOf(InstalledPlugin::class, $off);
        $this->app->forgetInstance(PluginRegistry::class);
        $this->assertNull($linked(), 'Nor one that is off.');
    }

    public function test_one_person_is_refreshed_and_another_persons_id_is_refused_as_one_of_none(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::MembersImportRefreshCreate, Permission::MembersImportRefreshView]);
        $this->held->hold($source->name(), self::personRecord('w1', 'Nova Sample'));
        $this->importFrom($source);
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'w1')->sole();
        $nova = $this->stored(Person::class)->whereKey($link->localId())->sole();
        $fromNowhere = $this->people->person();
        $this->permissions->authorize($adminId, $nova->public_id, $fromNowhere->public_id);
        [, $otherAdmin] = $this->signedIn([Permission::MembersImportRefreshCreate, Permission::MembersImportRefreshView]);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('w1', 'Nova Renamed'));

        $response = $this->callOperation('POST', '/api/v1/people/'.$nova->public_id.'/importRefreshes', null, $as);

        $response->assertStatus(202)->assertJsonPath('personId', $nova->public_id)->assertJsonPath('dryRun', false)->assertJsonPath('state', 'waiting');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->app->make(ImportEngine::class)->run((string) $response->json('id'));
        $this->assertSame('Nova Renamed', $this->stored(Person::class)->whereKey($nova->id)->sole()->display_name);
        $this->callOperation('POST', '/api/v1/people/'.$nova->public_id.'/importRefreshes', null, $as)->assertStatus(202);
        $this->callOperation('POST', '/api/v1/people/'.$nova->public_id.'/importRefreshes', null, $as)->assertStatus(409)->assertJsonPath('error.code', 'runInProgress');

        $notTheirs = $this->callOperation('POST', '/api/v1/people/'.$nova->public_id.'/importRefreshes', null, $otherAdmin);
        $missing = $this->callOperation('POST', '/api/v1/people/'.$this->ids->next()->value.'/importRefreshes', null, $otherAdmin);
        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $missing->assertStatus(403);
        $this->assertSame($missing->getContent(), $notTheirs->getContent(), 'Another person\'s id is refused as one that names nothing is.');
        $this->callOperation('POST', '/api/v1/people/'.$fromNowhere->public_id.'/importRefreshes', null, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/people/'.$nova->public_id.'/importRefreshes', ['dryRun' => true], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['dryRun']]]);
    }

    public function test_a_failed_run_is_answered_with_why_and_what_it_did(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportRunView]);
        $this->held->refuse($source->name(), new Refusal(RefusalCode::Unavailable, 'The field map is not set, so nothing is read.', 'Not set.'));
        $run = $this->importFrom($source, true);

        $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value, headers: $as)->assertStatus(200)
            ->assertJsonPath('state', 'failed')
            ->assertJsonPath('failure', 'The source refused a read: The field map is not set, so nothing is read.')
            ->assertJsonPath('madeCount', 0)->assertJsonPath('refusedCount', 0);
    }
}
