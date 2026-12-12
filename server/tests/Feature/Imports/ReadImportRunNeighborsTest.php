<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\Catalogue\Permission;
use App\Services\Imports\ImportRuns;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportTally;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicIdGenerator;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Integrations\PluginListsTestCase;

/**
 * readImportRunNeighbors (docs/design.md ADM-1, MIG-3): a run's place in the list of import runs, the newest
 * first, under the list's own filters: one source's runs, as its plugin's page lists them, or one state's. The
 * runs on either side are those beside it on the list's own pages, each named by when it started, or as not
 * started yet, and by nothing of the people it names; a run the filters leave out has no place and keeps its
 * neighbors by its own order; every caller the
 * list answers steps through it, a personal token and an integration key as a person holding the permission does;
 * every caller the list refuses is refused here in the same words and counted the same; and an id that names no
 * run is not found, as reading the run is not.
 */
final class ReadImportRunNeighborsTest extends PluginListsTestCase
{
    /** What the list asks. */
    private const array VIEW = [Permission::SystemImportRunView];

    public function test_a_sources_runs_on_either_side_are_those_beside_it_on_its_list_and_each_is_named_by_when_it_started(): void
    {
        $viewer = $this->signedIn($this->holding(self::VIEW));
        $source = $this->source();
        $other = $this->source();
        $first = $this->ended($source, null);
        $theOthers = $this->ended($other, null);
        $failed = $this->ended($source, 'The source could not be reached.');
        $waiting = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $waiting);

        $listed = $this->firstPage($viewer, '&pluginId='.$source->id->value);

        $this->assertSame([$waiting->publicId->value, $failed->publicId->value, $first->publicId->value], array_column($listed, 'id'), 'The source\'s runs, the newest first.');
        $this->assertStepsAs($viewer, '?pluginId='.$source->id->value, $listed, 'one source\'s runs');
        $placed = $this->neighborsOf($failed, $viewer, '?pluginId='.$source->id->value)->assertStatus(200);
        $this->assertSame('Not started yet', $placed->json('previous.name'), 'A run that waits is named as its row names it.');
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $placed->json('next.name'), 'A run is named by when it started, as the API writes a moment.');
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $placed->json('previous')), 'A neighbor carries its id, its tag and its name, and nothing else.');
        $this->assertNotContains($theOthers->publicId->value, [$placed->json('previous.id'), $placed->json('next.id')], 'Another source\'s run is no neighbor in a source\'s list.');
        $unfiltered = $this->firstPage($viewer, '');
        $this->assertStepsAs($viewer, '', array_slice($unfiltered, 0, 4), 'every run', ignoreLast: true);
    }

    public function test_a_run_the_filters_leave_out_has_no_place_an_unknown_run_is_not_found_and_the_read_takes_no_page(): void
    {
        $viewer = $this->signedIn($this->holding(self::VIEW));
        $source = $this->source();
        $finished = $this->ended($source, null);
        $failed = $this->ended($source, 'The source could not be reached.');

        $left = $this->neighborsOf($finished, $viewer, '?pluginId='.$source->id->value.'&state=failed')->assertStatus(200);

        $this->assertSame([$failed->publicId->value, null, null, 1, false], [$left->json('previous.id'), $left->json('next'), $left->json('place'), $left->json('totalSize'), $left->json('inList')], 'A run the filters leave out has no place, and keeps its neighbors by its own order.');
        $kept = $this->neighborsOf($failed, $viewer, '?pluginId='.$source->id->value.'&state=failed')->assertStatus(200);
        $this->assertSame([null, null, 1, 1, true], [$kept->json('previous'), $kept->json('next'), $kept->json('place'), $kept->json('totalSize'), $kept->json('inList')]);
        $unknown = $this->app->make(PublicIdGenerator::class)->next()->value;
        $read = $this->callOperation('GET', '/api/v1/importRuns/'.$unknown, headers: $viewer);
        $place = $this->callOperation('GET', '/api/v1/importRuns/'.$unknown.'/neighbors', headers: $viewer)->assertStatus(404);
        $this->assertSame([$read->status(), $read->json('error')], [$place->status(), $place->json('error')], 'Not found, as reading the run is not.');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'state' => 'done'] as $field => $value) {
            $this->neighborsOf($finished, $viewer, "?{$field}={$value}")->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    public function test_every_type_of_caller_the_list_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $source = $this->source();
        $this->ended($source, null);
        $run = $this->ended($source, null);
        $query = '?pluginId='.$source->id->value;
        foreach ($this->answeredCallers(self::VIEW) as $who => $headers) {
            $this->assertStepsAs($headers, $query, $this->firstPage($headers, '&pluginId='.$source->id->value), $who);
        }

        foreach ($this->refusedCallers(self::VIEW) as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/importRuns'.$query, headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($run, $headers, $query)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
    }

    /**
     * Hold each run of a stretch of the list to its place: the runs on either side, its place, the list's total,
     * and an answer that is not stored.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $query  The list's filters, as the read is given them.
     * @param  list<array{id: string}>  $listed  The list's first runs, in order, from its start.
     * @param  string  $case  The case, for a failure.
     * @param  bool  $ignoreLast  Whether the list goes on past the stretch, so the last run's next and the total are not held.
     */
    private function assertStepsAs(array $headers, string $query, array $listed, string $case, bool $ignoreLast = false): void
    {
        $total = (int) $this->callOperation('GET', '/api/v1/importRuns'.($query === '' ? '?' : $query.'&').'limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($listed as $at => $run) {
            if ($ignoreLast && $at === count($listed) - 1) {
                break;
            }
            $placed = $this->callOperation('GET', '/api/v1/importRuns/'.$run['id'].'/neighbors'.$query, headers: $headers)->assertStatus(200);
            $this->assertSame($listed[$at - 1]['id'] ?? null, $placed->json('previous.id'), "{$case}: before run {$at}.");
            $this->assertSame($listed[$at + 1]['id'] ?? null, $placed->json('next.id'), "{$case}: after run {$at}.");
            $this->assertSame([$at + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of run {$at}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }
    }

    /**
     * The list's first page of twenty, as the caller is given it.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filters  The list's filters, each after an ampersand.
     * @return list<array{id: string}> Each run listed, in order.
     */
    private function firstPage(array $headers, string $filters): array
    {
        $page = $this->callOperation('GET', '/api/v1/importRuns?limit=20'.$filters, headers: $headers)->assertStatus(200);

        return array_values(array_map(static fn (mixed $item): array => ['id' => (string) ((array) $item)['id']], (array) $page->json('items')));
    }

    /**
     * A dry run of a source that started and ended, as a worker runs one.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  ?string  $failure  Why it failed; null for one that finished.
     */
    private function ended(InstalledPlugin $source, ?string $failure): ImportRunRecord
    {
        $runs = $this->runs();
        $running = $runs->start($source, true, null, null, false);
        $this->assertInstanceOf(ImportRunRecord::class, $running);

        return $runs->finish($running, new ImportTally, [], $failure);
    }

    /**
     * The runs.
     */
    private function runs(): ImportRuns
    {
        return $this->app->make(ImportRuns::class);
    }

    /**
     * A run's place.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $query  The query, from its question mark, or nothing.
     * @return TestResponse<Response>
     */
    private function neighborsOf(ImportRunRecord $run, array $headers, string $query): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/neighbors'.$query, headers: $headers);
    }
}
