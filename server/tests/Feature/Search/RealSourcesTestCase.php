<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Http\Requests\Sessions\CreateSessionRequest;
use App\Services\Certifications\CertificationsSearchSource;
use App\Services\People\PeopleSearchSource;
use App\Services\Programs\ProgramsSearchSource;
use App\Services\Sessions\SessionsSearchSource;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchSources;
use Database\Fixtures\SessionFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * The base of the tests of the parts' own search sources (docs/design.md ADM-13, D212): the search part's
 * base, with the real sources of people, sessions, programs and certifications in place of the test's own, over real
 * records, real readers and the real permission function. Every change a test makes pushes the job that
 * keeps the fake engine's copy current, which the test drains; the words searched are made for each test,
 * so what other tests left in the records is never found.
 */
abstract class RealSourcesTestCase extends SearchTestCase
{
    protected SetUpForSessions $ground;

    protected SessionFixture $sessionFixture;

    /** How many statements were counted; null until the first count starts listening. */
    private ?int $counted = null;

    /** Whether statements are being counted now. */
    private bool $counting = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->ground = $this->app->make(SetUpForSessions::class);
        $this->sessionFixture = $this->app->make(SessionFixture::class);
        $this->useRealSources();
    }

    /**
     * Search through the parts' real sources from now on, people through the one given.
     *
     * @param  ?PeopleSearchSource  $people  The source of people; null for the one the container makes.
     */
    protected function useRealSources(?PeopleSearchSource $people = null): void
    {
        $people ??= $this->app->make(PeopleSearchSource::class);
        $this->sources = new SearchSources;
        $this->sources->add(SearchGroup::People, static fn (): SearchSource => $people);
        $this->sources->add(SearchGroup::Sessions, fn (): SearchSource => $this->app->make(SessionsSearchSource::class));
        $this->sources->add(SearchGroup::Programs, fn (): SearchSource => $this->app->make(ProgramsSearchSource::class));
        $this->sources->add(SearchGroup::Certifications, fn (): SearchSource => $this->app->make(CertificationsSearchSource::class));
        $this->swap(SearchSources::class, $this->sources);
        $this->listenAfresh();
    }

    /**
     * Call an operation, and forget the form request of making a session after it too.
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
        $this->app->forgetInstance(CreateSessionRequest::class);

        return $response;
    }

    /**
     * A word made for this test alone, which nothing else holds.
     */
    protected function word(): string
    {
        return 'w'.bin2hex(random_bytes(5));
    }

    /**
     * The source of a group, as the test's registry holds it.
     *
     * @param  SearchGroup  $group  The group.
     */
    protected function source(SearchGroup $group): SearchSource
    {
        $source = $this->sources->source($group);
        $this->assertNotNull($source);

        return $source;
    }

    /**
     * The document the fake engine holds for a record of a group; null for none.
     *
     * @param  SearchGroup  $group  The group.
     * @param  string  $id  The record's public id.
     */
    protected function held(SearchGroup $group, string $id): ?SearchDocument
    {
        return $this->engine->documents($this->source($group)->collection()->name)[$id] ?? null;
    }

    /**
     * Assert that the fake engine holds for a record what a rebuild would write.
     *
     * @param  SearchGroup  $group  The group.
     * @param  string  $id  The record's public id.
     */
    protected function assertHeldAsRebuilt(SearchGroup $group, string $id): void
    {
        $rebuilt = $this->source($group)->getDocuments([$id]);
        $this->assertCount(1, $rebuilt, 'The record has a document.');
        $this->assertEquals($rebuilt[0], $this->held($group, $id), 'The copy holds what a rebuild would write.');
    }

    /**
     * Plant a document in the fake engine for a record of a group, as if it had been written.
     *
     * @param  SearchGroup  $group  The group.
     * @param  string  $id  The record's public id.
     * @param  array<string, string|int|bool|list<string>>  $fields  Its fields.
     */
    protected function planted(SearchGroup $group, string $id, array $fields): void
    {
        $this->engine->plant($this->source($group)->collection()->name, new SearchDocument($id, $fields));
    }

    /**
     * The ids of one group's lines that a search of every group answers.
     *
     * @param  string  $words  The words.
     * @param  array<string, string>  $caller  The caller's headers.
     * @param  SearchGroup  $group  The group.
     * @return list<string>
     */
    protected function foundIn(string $words, array $caller, SearchGroup $group): array
    {
        $found = $this->search($words, $caller)->assertStatus(200);
        foreach ((array) $found->json('items') as $item) {
            if (is_array($item) && ($item['group'] ?? null) === $group->value) {
                return array_values(array_map(static fn (array $line): string => (string) $line['id'], (array) $item['results']['items']));
            }
        }

        return [];
    }

    /**
     * Assert that a caller finds nothing of a group by some words, in a search of every group and in the
     * group's own lines, and that no further page is offered.
     *
     * @param  string  $words  The words.
     * @param  array<string, string>  $caller  The caller's headers.
     * @param  SearchGroup  $group  The group.
     */
    protected function assertFindsNothing(string $words, array $caller, SearchGroup $group): void
    {
        $this->assertSame([], $this->foundIn($words, $caller, $group), "Nothing of {$group->value} is found by {$words}.");
        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->lines($group, $words, $caller)->assertStatus(200)->json()));
    }

    /**
     * How many statements reach the database while something runs, and what it gave.
     *
     * @template T
     *
     * @param  \Closure(): T  $run  What runs.
     * @return array{0: int, 1: T}
     */
    protected function statements(\Closure $run): array
    {
        if ($this->counted === null) {
            DB::listen(function (QueryExecuted $query): void {
                if ($this->counted !== null && $this->counting) {
                    $this->counted++;
                }
            });
        }
        $this->counted = 0;
        $this->counting = true;
        try {
            $given = $run();
        } finally {
            $this->counting = false;
        }

        return [(int) $this->counted, $given];
    }
}
