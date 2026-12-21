<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Search\SearchConfigureResult;
use App\Jobs\Search\CatchUpSearch;
use App\Models\People\Person;
use App\Services\Search\SearchCopy;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCopyResult;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Search\FakeSearchEngine;

/**
 * Keeping the engine's copy in step with the records (docs/design.md ADM-13, D212, AUD-1): a change
 * pushes one job in its own transaction, and the job, once the queue is drained, leaves the document a
 * rebuild would; a change rolled back pushes nothing, and where search is not set up nothing is pushed;
 * the catch-up converges an outage and a change of a collection's fields, a window a run; a merged person's document is
 * removed, and a rebuild writes none; and the commands say what they did.
 */
final class SearchKeptCurrentTest extends SearchTestCase
{
    public function test_a_write_through_the_api_then_a_drained_job_queue_leaves_the_document_a_rebuild_would(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $person = $this->people->person(name: 'Hollis Before');
        $this->peopleSource->offer($person);
        $this->rebuilt();
        $before = $this->waiting();

        $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/legalName', ['legalName' => 'Hollis Afterward'], $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))->assertStatus(200);

        $this->assertSame($before + 1, $this->waiting(), 'One job, pushed with the change.');
        $this->assertSame('Hollis Before', $this->held($person->public_id)?->fields['name'], 'Nothing reaches the engine inside the change.');
        $this->drain();
        $this->assertSame($this->peopleSource->getDocuments([$person->public_id])[0]->digest(), $this->held($person->public_id)?->digest());
        $this->assertSame([$person->public_id], array_column((array) $this->search('afterward', $admin)->json('items.0.results.items'), 'id'));
        $compared = $this->copy()->compare();
        $this->assertIsArray($compared);
        $this->assertFalse($this->outcome($compared, SearchGroup::People)->differed(), 'The copy is what a rebuild would write.');
    }

    public function test_a_change_rolled_back_pushes_nothing_and_where_search_is_not_set_up_nothing_is_pushed(): void
    {
        $person = $this->people->person(name: 'Marlow Kept');
        $this->peopleSource->offer($person);
        $records = $this->app->make(PersonRepository::class);
        $before = $this->waiting();

        try {
            DB::transaction(function () use ($records, $person): void {
                $records->setLegalName($person, 'Marlow Rolled');

                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame($before, $this->waiting(), 'A change rolled back pushes nothing.');
        $records->setLegalName($person, 'Marlow Kept Again');
        $this->assertSame($before + 1, $this->waiting(), 'The same change committed pushes one job.');
        $this->bindNoEngine();
        $records->setLegalName($person, 'Marlow Unsearched');

        $this->assertSame($before + 1, $this->waiting(), 'Where search is not set up no job is pushed.');
    }

    public function test_an_outage_is_converged_by_the_catch_up_and_the_status_fails_until_it_is(): void
    {
        $person = $this->people->person(name: 'Sorrel Old');
        $this->peopleSource->offer($person);
        $this->rebuilt();
        $this->engine->plant('testPeople', new SearchDocument('nobodyAtAll', ['name' => 'Sorrel Ghost']));
        $this->engine->breakDown();
        $this->app->make(PersonRepository::class)->setLegalName($person, 'Sorrel New');
        $this->drain();
        $this->engine->mend();
        $this->assertSame('Sorrel Old', $this->held($person->public_id)?->fields['name'], 'The job could not write while the engine was down.');

        [$failing, $differs] = $this->runCommand('mh:search:status');
        $this->assertSame(1, $failing);
        $this->assertStringContainsString('people: 2 documents for 1 records, 0 missing, 1 out of date, 1 for no record.', $differs);
        $this->runCommand('mh:scheduling:run-job', ['job' => CatchUpSearch::key()]);
        [$passing, $inStep] = $this->runCommand('mh:search:status');

        $this->assertSame(0, $passing, $inStep);
        $this->assertSame('Sorrel New', $this->held($person->public_id)?->fields['name']);
        $this->assertNull($this->held('nobodyAtAll'), 'What has no record is removed.');
    }

    public function test_changed_fields_remake_the_collection_and_refill_it(): void
    {
        $person = $this->people->person(name: 'Tamsin Fields');
        $this->peopleSource->offer($person);
        $this->rebuilt();
        $this->peopleSource->withPhone = true;

        $outcomes = $this->copy()->catchUp();

        $this->assertIsArray($outcomes);
        $people = $this->outcome($outcomes, SearchGroup::People);
        $this->assertSame([SearchConfigureResult::Remade, 1, 0], [$people->fit, $people->missing, $people->held], 'Remade, so empty, so the record is missing.');
        $this->assertSame(1, $people->written);
        $this->assertNotNull($this->engine->collection('testPeople')?->field('phone'));
        $this->assertNotNull($this->held($person->public_id));
    }

    public function test_a_catch_up_works_one_window_and_leaves_the_rest_to_the_next_run(): void
    {
        foreach (['Aster One', 'Aster Two', 'Aster Three'] as $name) {
            $this->peopleSource->offer($this->people->person(name: $name));
        }
        $copy = $this->app->make(SearchCopy::class, ['window' => 2]);

        $first = $copy->catchUp();
        $this->assertIsArray($first);
        $this->assertSame([2, 2], [$this->outcome($first, SearchGroup::People)->records, $this->outcome($first, SearchGroup::People)->written]);
        $this->assertCount(2, $this->engine->documents('testPeople'), 'The first run leaves the third person to the next.');
        $second = $copy->catchUp();
        $this->assertIsArray($second);
        $this->assertSame([1, 1], [$this->outcome($second, SearchGroup::People)->records, $this->outcome($second, SearchGroup::People)->written]);
        $this->assertCount(3, $this->engine->documents('testPeople'));
        $third = $copy->catchUp();
        $this->assertIsArray($third);
        $this->assertSame([2, 0], [$this->outcome($third, SearchGroup::People)->records, $this->outcome($third, SearchGroup::People)->written], 'At the end it starts again from the first id, and finds it in step.');
    }

    public function test_a_merge_removes_the_merged_person_s_document_and_a_rebuild_writes_none(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $kept = $this->people->person(name: 'Primrose Kept');
        $merged = $this->people->person(name: 'Primrose Quenby');
        $this->peopleSource->offer($kept);
        $this->peopleSource->offer($merged);
        $this->rebuilt();
        $this->assertNotNull($this->held($merged->public_id), 'The copy held the person first.');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged));
        $this->drain();

        $this->assertNull($this->held($merged->public_id));
        $this->assertSame([], array_filter($this->engine->documents('testPeople'), static fn (SearchDocument $document): bool => in_array('quenby', FakeSearchEngine::wordsOf(implode(' ', array_filter($document->fields, is_string(...)))), true)), 'No document holds the merged person\'s words.');
        $this->rebuilt();
        $this->assertNull($this->held($merged->public_id), 'A rebuild writes none.');
        $this->assertSame(['items' => []], ApiTestCase::withoutTags($this->search('quenby', $admin)->assertStatus(200)->json()));
        $this->engine->breakDown();
        $this->search('quenby', $admin)->assertStatus(503)->assertJsonMissingPath('items');
    }

    public function test_the_commands_say_what_they_did_and_a_second_run_meets_the_claim(): void
    {
        $person = $this->people->person(name: 'Rowan Command');
        $this->peopleSource->offer($person);
        $this->sessionsSource->write('evtRowan1', 'Rowan evening');

        [$rebuilt, $said] = $this->runCommand('mh:search:rebuild');
        [$one, $people] = $this->runCommand('mh:search:rebuild', ['group' => 'people']);
        [$unknown, $refused] = $this->runCommand('mh:search:rebuild', ['group' => 'nothing']);
        config(['database.connections.anotherRun' => config('database.connections.'.config('database.default'))]);
        $another = DB::connection('anotherRun');
        $another->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [SearchCopy::RUN_LOCK]);
        try {
            [$claimed, $waits] = $this->runCommand('mh:search:catch-up');
        } finally {
            $another->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [SearchCopy::RUN_LOCK]);
            $another->disconnect();
        }
        [$caughtUp, $nothingToDo] = $this->runCommand('mh:search:catch-up');

        $this->assertSame([0, "people: 1 written, 0 removed, 0 failed.\nsessions: 1 written, 0 removed, 0 failed.\n0 collection(s) that no group declares removed."], [$rebuilt, trim($said)]);
        $this->assertSame([0, 'people: 1 written, 0 removed, 0 failed.'], [$one, trim($people)]);
        $this->assertSame(1, $unknown);
        $this->assertStringContainsString('There is no search group nothing.', $refused);
        $this->assertSame(1, $claimed);
        $this->assertStringContainsString('Another run is bringing the search copy in step now.', $waits);
        $this->assertSame([0, "people: 0 written, 0 removed, 0 failed.\nsessions: 0 written, 0 removed, 0 failed."], [$caughtUp, trim($nothingToDo)]);
    }

    public function test_a_rebuild_of_every_group_removes_a_collection_no_group_declares_and_says_so(): void
    {
        $this->engine->fit(new SearchCollection('pages', [SearchField::searchedText('title')]));
        $this->sessionsSource->write('evtLeft1', 'Left evening');

        [$one] = $this->runCommand('mh:search:rebuild', ['group' => 'sessions']);
        $this->assertSame(0, $one);
        $this->assertNotNull($this->engine->collection('pages'), 'A rebuild of one group leaves the others.');

        [$rebuilt, $said] = $this->runCommand('mh:search:rebuild');

        $this->assertSame(0, $rebuilt);
        $this->assertStringContainsString('1 collection(s) that no group declares removed.', $said);
        $this->assertNull($this->engine->collection('pages'));
        $this->assertNotNull($this->engine->collection('testSessions'), 'A collection a group declares stays.');
    }

    public function test_the_catch_up_is_scheduled_hourly_and_does_nothing_where_search_is_not_set_up_and_the_status_names_the_variable(): void
    {
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (object $event): bool => ($event->description ?? null) === CatchUpSearch::key()));
        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
        $this->bindNoEngine();

        [$status, $said] = $this->runCommand('mh:search:status');

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Search is not set up yet: set MH_SEARCH_KEY in the server\'s environment.', $said);
        $calls = $this->engine->calls;
        [$ran, $output] = $this->runCommand('mh:scheduling:run-job', ['job' => CatchUpSearch::key()]);
        $this->assertSame(0, $ran, $output);
        $this->assertSame($calls, $this->engine->calls, 'The engine is not asked.');
    }

    /**
     * Write the copy from the sources, as a rebuild does.
     */
    private function rebuilt(): void
    {
        $this->assertIsArray($this->copy()->rebuild());
    }

    /**
     * The part's copy.
     */
    private function copy(): SearchCopy
    {
        return $this->app->make(SearchCopy::class);
    }

    /**
     * The document of a person the engine holds; null for none.
     *
     * @param  string  $id  The document's id.
     */
    private function held(string $id): ?SearchDocument
    {
        return $this->engine->documents('testPeople')[$id] ?? null;
    }

    /**
     * One group's outcome of a run.
     *
     * @param  list<SearchCopyResult>  $outcomes  The outcomes.
     * @param  SearchGroup  $group  The group.
     */
    private function outcome(array $outcomes, SearchGroup $group): SearchCopyResult
    {
        foreach ($outcomes as $outcome) {
            if ($outcome->group === $group) {
                return $outcome;
            }
        }
        $this->fail("No outcome of {$group->value}.");
    }
}
