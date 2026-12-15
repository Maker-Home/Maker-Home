<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Search\ReadSearchNeighborsRequest;
use App\Services\Search\SearchCopy;
use App\Services\Search\SearchResources;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchSources;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Search\SessionsTestSource;

/**
 * A result's neighbors among its group's lines of a search (docs/design.md ADM-1, ADM-14), through the
 * whole API layer: the lines on either side of a result, none past either end, a document the final
 * check drops passed over so the neighbors are lines the caller is given, a result no longer among the
 * lines placed by the place its link carried, a record the caller may not be given and an id that names
 * nothing each not found, a group not asked for the caller refused, the input held to its declaration,
 * search not set up or down unavailable, and the cost of one call to the engine and one read of the lines
 * whatever the number of results.
 */
final class SearchNeighborsTest extends SearchTestCase
{
    public function test_a_result_in_the_middle_has_the_lines_on_either_side_and_neither_a_place_nor_a_total(): void
    {
        [, $member] = $this->signedIn();
        $ids = $this->events(5, 'Lathe night');

        $read = $this->neighbors($ids[2], 'lathe', 3, $member)->assertStatus(200);

        $this->assertRespondsAsDeclared($read);
        $read->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([
            'previous' => ['id' => $ids[1], 'name' => 'Lathe night'],
            'next' => ['id' => $ids[3], 'name' => 'Lathe night'],
            'place' => null,
            'totalSize' => null,
            'totalSizeIsMore' => false,
            'inList' => true,
        ], ApiTestCase::withoutTags($read->json()));
        $this->assertSame($ids[1], $this->neighbors($ids[2], 'lathe', 40, $member)->assertStatus(200)->json('previous.id'), 'A result among the lines stands where it is, whatever place its link carried.');
    }

    public function test_the_first_result_has_none_before_it_and_the_last_none_after_it(): void
    {
        [, $member] = $this->signedIn();
        $ids = $this->events(3, 'Bandsaw night');

        $first = $this->neighbors($ids[0], 'bandsaw', 1, $member)->assertStatus(200);
        $last = $this->neighbors($ids[2], 'bandsaw', 3, $member)->assertStatus(200);

        $this->assertSame([null, $ids[1]], [$first->json('previous'), $first->json('next.id')]);
        $this->assertSame([$ids[1], null], [$last->json('previous.id'), $last->json('next')]);
    }

    public function test_a_document_the_check_drops_is_passed_over_so_the_neighbors_are_lines_the_caller_is_given(): void
    {
        [, $member] = $this->signedIn();
        $ids = $this->sortedIds(3);
        $this->sessionsSource->write($ids[0], 'Drill night');
        $this->sessionsSource->write($ids[1], 'Drill night', published: false);
        $this->sessionsSource->write($ids[2], 'Drill night');
        $this->rebuilt();
        $this->plantPublished($ids[1], 'Drill night');

        $first = $this->neighbors($ids[0], 'drill', 1, $member)->assertStatus(200);
        $last = $this->neighbors($ids[2], 'drill', 2, $member)->assertStatus(200);

        $this->assertSame([null, $ids[2]], [$first->json('previous'), $first->json('next.id')]);
        $this->assertSame([$ids[0], null], [$last->json('previous.id'), $last->json('next')]);
    }

    public function test_a_result_no_longer_among_the_lines_keeps_the_place_its_link_carried(): void
    {
        [, $member] = $this->signedIn();
        $ids = $this->events(5, 'Router night');
        $this->sessionsSource->write($ids[2], 'Sanding night');
        $this->rebuilt();

        $read = $this->neighbors($ids[2], 'router', 3, $member)->assertStatus(200);
        $past = $this->neighbors($ids[2], 'router', 9, $member)->assertStatus(200);

        $this->assertSame([$ids[1], $ids[3], false], [$read->json('previous.id'), $read->json('next.id'), $read->json('inList')]);
        $this->assertSame([$ids[4], null, false], [$past->json('previous.id'), $past->json('next'), $past->json('inList')], 'Past the end of the lines, the last line stands before it.');
    }

    public function test_a_record_the_caller_may_not_be_given_and_an_id_that_names_nothing_are_each_not_found_alike(): void
    {
        [, $member] = $this->signedIn();
        $ids = $this->sortedIds(2);
        $this->sessionsSource->write($ids[0], 'Welding night');
        $this->sessionsSource->write($ids[1], 'Welding night', published: false);
        $this->rebuilt();
        $this->plantPublished($ids[1], 'Welding night');

        $hidden = $this->neighbors($ids[1], 'welding', 2, $member)->assertStatus(404);
        $nothing = $this->neighbors($this->unknownId()->value, 'welding', 2, $member)->assertStatus(404);

        $this->assertSame('notFound', $hidden->json('error.code'));
        $this->assertSame($hidden->json('error'), $nothing->json('error'));
        $this->neighbors('not-an-id', 'welding', 2, $member)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_group_not_asked_for_the_caller_is_refused_and_a_narrowed_token_reads_only_the_groups_of_its_areas(): void
    {
        [, $member] = $this->signedIn();
        [$admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView]);
        $person = $this->people->person(name: 'Ada Quillfeather');
        $this->peopleSource->offer($person);
        $ids = $this->events(2, 'Quill night');
        $sessions = $this->callers->withPersonalToken($admin, [TokenScope::SystemRead, TokenScope::EventsRead, TokenScope::RolePowers])['headers'];
        $whole = $this->callers->withPersonalToken($admin)['headers'];

        $this->neighbors($person->public_id, 'quill', 1, $member, SearchGroup::People)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->neighbors($person->public_id, 'quill', 1, $sessions, SearchGroup::People)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($ids[1], $this->neighbors($ids[0], 'quill', 1, $sessions)->assertStatus(200)->json('next.id'));
        $this->assertSame(['previous' => null, 'next' => null, 'place' => null, 'totalSize' => null, 'totalSizeIsMore' => false, 'inList' => true], ApiTestCase::withoutTags($this->neighbors($person->public_id, 'quill', 1, $whole, SearchGroup::People)->assertStatus(200)->json()), 'A token of everything reads as its person.');
    }

    public function test_the_input_is_held_to_its_declaration(): void
    {
        [, $member] = $this->signedIn();
        $ids = $this->events(1, 'Laser night');

        $this->neighbors($ids[0], 'laser', 0, $member)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['at']]]);
        $this->neighbors($ids[0], 'laser', SearchResources::DEEPEST + 1, $member)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', $this->path(SearchGroup::Sessions, $ids[0]).'?at=1', null, $member)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['search']]]);
        $this->neighbors($ids[0], 'laser', SearchResources::DEEPEST, $member)->assertStatus(200);
    }

    public function test_with_search_not_set_up_or_the_engine_down_it_is_refused_as_unavailable(): void
    {
        [, $member] = $this->signedIn();
        $ids = $this->events(1, 'Kiln night');
        $this->engine->breakDown();

        $down = $this->neighbors($ids[0], 'kiln', 1, $member)->assertStatus(503);

        $this->assertRespondsAsDeclared($down);
        $this->assertSame(['unavailable', SearchResources::NOT_WORKING], [$down->json('error.code'), $down->json('error.message')]);
        $this->engine->mend();
        $this->bindNoEngine();
        $this->neighbors($ids[0], 'kiln', 1, $member)->assertStatus(503)->assertJsonPath('error.message', 'Search is not set up yet.');
    }

    public function test_one_call_to_the_engine_and_one_read_of_the_lines_whatever_the_number_of_results(): void
    {
        [, $member] = $this->signedIn();
        $counted = new class($this->sessionsSource) implements SearchSource
        {
            /** How many times the lines were read. */
            public int $reads = 0;

            /** @var list<int> How many hits each read of the lines held. */
            public array $read = [];

            /**
             * @param  SessionsTestSource  $source  The source it counts the reads of.
             */
            public function __construct(private readonly SessionsTestSource $source) {}

            /**
             * The source's group.
             */
            #[\Override]
            public function group(): SearchGroup
            {
                return $this->source->group();
            }

            /**
             * The source's permissions.
             *
             * @return list<Permission>
             */
            #[\Override]
            public function permissions(): array
            {
                return $this->source->permissions();
            }

            /**
             * The source's collection.
             */
            #[\Override]
            public function collection(): SearchCollection
            {
                return $this->source->collection();
            }

            /**
             * The types the source watches.
             *
             * @return list<string>
             */
            #[\Override]
            public function watches(): array
            {
                return $this->source->watches();
            }

            /**
             * The documents a changed record feeds in the source.
             *
             * @param  ChangedRecord  $record  The record.
             * @return list<string>
             */
            #[\Override]
            public function listFedBy(ChangedRecord $record): array
            {
                return $this->source->listFedBy($record);
            }

            /**
             * The source's ids.
             *
             * @param  ?string  $after  The last id of the page before.
             * @param  int  $limit  The most to answer.
             * @return list<string>
             */
            #[\Override]
            public function listIds(?string $after, int $limit): array
            {
                return $this->source->listIds($after, $limit);
            }

            /**
             * The source's documents.
             *
             * @param  list<string>  $ids  The ids.
             * @return list<SearchDocument>
             */
            #[\Override]
            public function getDocuments(array $ids): array
            {
                return $this->source->getDocuments($ids);
            }

            /**
             * The source's ask.
             *
             * @param  Caller  $caller  Who asked.
             * @param  string  $words  The words.
             * @param  int  $limit  The most to ask for.
             * @param  int  $offset  The place to start from.
             */
            #[\Override]
            public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
            {
                return $this->source->getQuery($caller, $words, $limit, $offset);
            }

            /**
             * The source's lines, counting the read and its hits.
             *
             * @param  Caller  $caller  Who asked.
             * @param  list<SearchHit>  $hits  The hits.
             * @return list<SearchResult>
             */
            #[\Override]
            public function listLines(Caller $caller, array $hits): array
            {
                $this->reads++;
                $this->read[] = count($hits);

                return $this->source->listLines($caller, $hits);
            }
        };
        $few = $this->events(3, 'Mill night');
        $many = $this->events(260, 'Grinder night');
        $this->sources = new SearchSources;
        $this->sources->add(SearchGroup::Sessions, static fn (): SearchSource => $counted);
        $this->swap(SearchSources::class, $this->sources);
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        $costs = [];
        foreach ([[$few[1], 'mill', 2], [$many[130], 'grinder', 131], [$this->unknownId()->value, 'grinder', SearchResources::DEEPEST]] as [$id, $words, $at]) {
            $calls = $this->engine->calls;
            $reads = $counted->reads;
            DB::enableQueryLog();
            DB::flushQueryLog();
            $status = $this->neighbors($id, $words, $at, $member)->getStatusCode();
            $statements = count(DB::getQueryLog());
            DB::disableQueryLog();
            $costs[] = [$this->engine->calls - $calls, $counted->reads - $reads, $statements];
            $this->assertContains($status, [200, 404]);
        }

        $this->assertSame([1, 1], [$costs[0][0], $costs[0][1]], 'One call to the engine and one read of the lines.');
        $this->assertSame([1, 1], [$costs[1][0], $costs[1][1]]);
        $this->assertSame($costs[0][2], $costs[1][2], 'The statements do not grow with the number of results.');
        $this->assertLessThanOrEqual(SearchResources::DEEPEST + 1, max([0, ...$counted->read]), 'The read holds at most the best 250 and the record.');
        $this->assertSame(SearchResources::DEEPEST + 1, $counted->read[2], 'A record not among the best 250 is read with them.');
    }

    /**
     * Call the operation, and forget its form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ReadSearchNeighborsRequest::class);

        return $response;
    }

    /**
     * A result's neighbors, as a caller.
     *
     * @param  string  $id  The result's id.
     * @param  string  $words  The words.
     * @param  int  $at  The place its link carried.
     * @param  array<string, string>  $caller  The caller's headers.
     * @param  SearchGroup  $group  The group.
     * @return TestResponse<Response>
     */
    private function neighbors(string $id, string $words, int $at, array $caller, SearchGroup $group = SearchGroup::Sessions): TestResponse
    {
        return $this->callOperation('GET', $this->path($group, $id).'?'.http_build_query(['search' => $words, 'at' => $at]), null, $caller);
    }

    /**
     * The path of a result's neighbors.
     *
     * @param  SearchGroup  $group  The group.
     * @param  string  $id  The result's id.
     */
    private function path(SearchGroup $group, string $id): string
    {
        return '/api/v1/searchGroups/'.$group->value.'/results/'.$id.'/neighbors';
    }

    /**
     * Published sessions of one title, written to the copy, by ids in the engine's order for words that
     * match each alike.
     *
     * @param  int  $count  How many.
     * @param  string  $title  Their title.
     * @return list<string>
     */
    private function events(int $count, string $title): array
    {
        $ids = $this->sortedIds($count);
        foreach ($ids as $id) {
            $this->sessionsSource->write($id, $title);
        }
        $this->rebuilt();

        return $ids;
    }

    /**
     * Fresh public ids, in the order the engine breaks ties by.
     *
     * @param  int  $count  How many.
     * @return list<string>
     */
    private function sortedIds(int $count): array
    {
        $ids = [];
        for ($n = 0; $n < $count; $n++) {
            $ids[] = $this->ids->next()->value;
        }
        usort($ids, strcmp(...));

        return $ids;
    }

    /**
     * Plant in the copy a document that says a session is published for everyone.
     *
     * @param  string  $id  The session's id.
     * @param  string  $title  Its title.
     */
    private function plantPublished(string $id, string $title): void
    {
        $this->engine->plant('testSessions', new SearchDocument($id, ['title' => $title, 'published' => true, 'private' => false, 'endsAt' => now()->getTimestamp() + 3600, 'audience' => [SessionsTestSource::EVERYONE]]));
    }

    /**
     * Write the copy from the sources, as a rebuild does.
     */
    private function rebuilt(): void
    {
        $this->assertIsArray($this->app->make(SearchCopy::class)->rebuild());
    }
}
