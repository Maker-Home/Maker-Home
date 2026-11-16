<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Jobs\Search\RebuildSearch;
use App\Services\Search\SearchCopy;
use Illuminate\Support\Facades\DB;

/**
 * How search stands, and ordering the copy rebuilt, for an admin (docs/design.md ADM-13, R602): the read
 * answers whether search is set up and working, whether a run holds the claim, and each group's records
 * beside its documents, and a down engine is an answer and not a refusal; the act pushes one job that
 * rebuilds the copy, and is refused where search is not set up and while a run holds the claim. Each asks
 * its own permission and the widest scope, and neither answer is stored along the way.
 */
final class SearchStateTest extends SearchTestCase
{
    public function test_the_state_answers_each_group_s_records_and_documents_in_the_fixed_order(): void
    {
        [, $admin] = $this->signedIn([Permission::SystemSearchView]);
        foreach (['Ada Counted', 'Bea Counted'] as $name) {
            $this->peopleSource->offer($this->people->person(name: $name));
        }
        $this->eventsSource->write('evtCounted1', 'Counted evening');
        $this->assertIsArray($this->app->make(SearchCopy::class)->rebuild());
        $this->peopleSource->offer($this->people->person(name: 'Cy Uncopied'));

        $state = $this->callOperation('GET', '/api/v1/searchState', null, $admin)->assertStatus(200);

        $this->assertSame(['setUp' => true, 'working' => true, 'rebuilding' => false, 'groups' => [
            ['group' => 'people', 'records' => 3, 'documents' => 2],
            ['group' => 'events', 'records' => 1, 'documents' => 1],
        ]], $state->json());
        $this->assertSame('no-store', $state->headers->get('Cache-Control'));
    }

    public function test_a_collection_not_yet_made_holds_no_document_and_a_down_engine_is_an_answer_with_no_documents(): void
    {
        [, $admin] = $this->signedIn([Permission::SystemSearchView]);
        $this->peopleSource->offer($this->people->person(name: 'Dee Unmade'));

        $unmade = $this->callOperation('GET', '/api/v1/searchState', null, $admin)->assertStatus(200);
        $this->engine->breakDown();
        $down = $this->callOperation('GET', '/api/v1/searchState', null, $admin)->assertStatus(200);

        $this->assertSame([['group' => 'people', 'records' => 1, 'documents' => 0], ['group' => 'events', 'records' => 0, 'documents' => 0]], $unmade->json('groups'));
        $this->assertSame([true, false], [$down->json('setUp'), $down->json('working')]);
        $this->assertSame([['group' => 'people', 'records' => 1, 'documents' => null], ['group' => 'events', 'records' => 0, 'documents' => null]], $down->json('groups'), 'A down engine says no documents.');
    }

    public function test_where_search_is_not_set_up_the_state_says_so_and_a_rebuild_is_refused_and_nothing_is_pushed(): void
    {
        [, $admin] = $this->signedIn([Permission::SystemSearchView, Permission::SystemSearchManage]);
        $this->bindNoEngine();
        $before = $this->waiting();

        $state = $this->callOperation('GET', '/api/v1/searchState', null, $admin)->assertStatus(200);
        $rebuild = $this->callOperation('POST', '/api/v1/searchRebuilds', [], $admin)->assertStatus(503);

        $this->assertSame([false, false, false], [$state->json('setUp'), $state->json('working'), $state->json('rebuilding')]);
        $this->assertSame([null, null], array_column((array) $state->json('groups'), 'documents'));
        $this->assertSame(['unavailable', 'Search is not set up yet.'], [$rebuild->json('error.code'), $rebuild->json('error.message')]);
        $this->assertSame($before, $this->waiting(), 'No job is pushed.');
    }

    public function test_a_rebuild_is_answered_at_once_with_what_was_ordered_and_one_job_rebuilds_the_copy(): void
    {
        [, $admin] = $this->signedIn([Permission::SystemSearchManage]);
        $person = $this->people->person(name: 'Eli Rebuilt');
        $this->peopleSource->offer($person);
        $this->eventsSource->write('evtRebuilt1', 'Rebuilt evening');
        $before = $this->waiting();

        $one = $this->callOperation('POST', '/api/v1/searchRebuilds', ['group' => 'people'], $admin)->assertStatus(202);

        $this->assertSame($before + 1, $this->waiting(), 'One job is pushed.');
        $this->assertSame('people', $one->json('group'));
        $this->assertIsString($one->json('startedAt'));
        $this->assertSame('no-store', $one->headers->get('Cache-Control'));
        $this->assertSame([], $this->engine->documents('testPeople'), 'Nothing is written before a worker takes the job.');
        $this->drain();
        $this->assertSame([$person->public_id], array_keys($this->engine->documents('testPeople')));
        $this->assertSame([], $this->engine->documents('testEvents'), 'Only the group ordered is rebuilt.');

        $all = $this->callOperation('POST', '/api/v1/searchRebuilds', [], $admin)->assertStatus(202);
        $this->assertNull($all->json('group'), 'Nothing named is every group.');
        $this->drain();
        $this->assertSame(['evtRebuilt1'], array_keys($this->engine->documents('testEvents')));
    }

    public function test_while_a_run_holds_the_claim_the_state_says_so_and_a_rebuild_is_a_conflict(): void
    {
        [, $admin] = $this->signedIn([Permission::SystemSearchView, Permission::SystemSearchManage]);
        $before = $this->waiting();
        config(['database.connections.anotherRun' => config('database.connections.'.config('database.default'))]);
        $another = DB::connection('anotherRun');
        $another->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [SearchCopy::RUN_LOCK]);
        try {
            $state = $this->callOperation('GET', '/api/v1/searchState', null, $admin)->assertStatus(200);
            $refused = $this->callOperation('POST', '/api/v1/searchRebuilds', [], $admin)->assertStatus(409);
        } finally {
            $another->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [SearchCopy::RUN_LOCK]);
            $another->disconnect();
        }
        $after = $this->callOperation('GET', '/api/v1/searchState', null, $admin)->assertStatus(200);

        $this->assertTrue($state->json('rebuilding'));
        $this->assertFalse($after->json('rebuilding'));
        $this->assertSame('searchRunInProgress', $refused->json('error.code'));
        $this->assertSame($before, $this->waiting(), 'No job is pushed.');
    }

    public function test_a_job_that_meets_the_claim_does_nothing(): void
    {
        $this->peopleSource->offer($this->people->person(name: 'Fay Waiting'));
        config(['database.connections.anotherRun' => config('database.connections.'.config('database.default'))]);
        $another = DB::connection('anotherRun');
        $another->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [SearchCopy::RUN_LOCK]);
        try {
            $this->app->call([new RebuildSearch(null), 'handle']);
        } finally {
            $another->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [SearchCopy::RUN_LOCK]);
            $another->disconnect();
        }

        $this->assertSame([], $this->engine->documents('testPeople'));
    }

    public function test_each_asks_its_own_permission_and_the_widest_scope(): void
    {
        [, $viewer] = $this->signedIn([Permission::SystemSearchView]);
        [, $member] = $this->signedIn();
        [$admin] = $this->signedIn([Permission::SystemSearchView, Permission::SystemSearchManage]);
        [, $personal] = $this->signedIn([], TokenScope::PersonalToken, $admin);

        $this->callOperation('POST', '/api/v1/searchRebuilds', [], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'system.search.manage');
        $this->callOperation('GET', '/api/v1/searchState', null, $member)->assertStatus(403)->assertJsonPath('error.permission', 'system.search.view');
        $this->callOperation('GET', '/api/v1/searchState', null, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', '/api/v1/searchRebuilds', [], $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_a_field_not_declared_a_group_that_is_none_and_a_blank_group_are_refused(): void
    {
        [, $admin] = $this->signedIn([Permission::SystemSearchManage]);
        $before = $this->waiting();

        foreach ([['groups' => 'people'], ['group' => 'nothing'], ['group' => ''], ['group' => null]] as $body) {
            $this->callOperation('POST', '/api/v1/searchRebuilds', $body, $admin)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        }

        $this->assertSame($before, $this->waiting());
    }
}
