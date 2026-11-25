<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Search\ReadSearchNeighborsRequest;
use App\Services\Search\SearchCopy;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who is refused a search result's neighbors, and who is told it is not there (docs/design.md SEC-10,
 * ADM-1, API-18), through the whole API layer: the caller is judged before anything is looked for, so a
 * personal token its person narrowed to another area is refused, naming the group's key, for a person on
 * record and for an id of none alike, and the engine is not asked; the same person's token that is not
 * narrowed is given the person and told an id of none is not found.
 */
final class SearchNeighborsRefusalTest extends SearchTestCase
{
    public function test_a_token_not_given_the_group_s_area_is_refused_alike_and_a_token_given_it_is_told_not_found(): void
    {
        $person = $this->people->person(name: 'Ada Quillsplit');
        $this->peopleSource->offer($person);
        $this->assertIsArray($this->app->make(SearchCopy::class)->rebuild());
        [$admin, $whole] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $narrowed = $this->callers->withPersonalToken($admin, [TokenScope::SystemRead, TokenScope::EventsRead, TokenScope::RolePowers])['headers'];
        $calls = $this->engine->calls;

        $stranger = $this->neighbors($person->public_id, $narrowed)->assertStatus(403);
        $none = $this->neighbors($this->unknownId()->value, $narrowed)->assertStatus(403);

        $this->assertSame('permissionMissing', $stranger->json('error.code'));
        $this->assertSame(Permission::MembersPersonListView->value, $stranger->json('error.permission'));
        $this->assertSame($stranger->json('error'), $none->json('error'), 'A person on record and an id of none are refused alike.');
        $this->assertSame($calls, $this->engine->calls, 'The engine is not asked for a caller the group is not asked for.');
        $this->neighbors($person->public_id, $whole)->assertStatus(200);
        $this->neighbors($this->unknownId()->value, $whole)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    /**
     * Call the operation, and forget the form request of the neighbors after it.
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
     * A result's neighbors in the people group at the first place, as a caller.
     *
     * @param  string  $id  The result's id.
     * @param  array<string, string>  $caller  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighbors(string $id, array $caller): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/searchGroups/'.SearchGroup::People->value.'/results/'.$id.'/neighbors?'.http_build_query(['search' => 'quillsplit', 'at' => 1]), null, $caller);
    }
}
