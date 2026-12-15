<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Search\ReadSearchNeighborsRequest;
use App\Models\People\Person;
use App\Services\Search\SearchCopy;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Search by an integration key that calls alone (docs/design.md ADM-13, ADM-14, PRM-3, API-22), through
 * the whole API layer, with the clock stopped: a key given the permission to search is asked the groups
 * whose list permission it holds and given the lines those permissions show, in each of the three
 * operations, as a person is; given the permission to search alone it is given no group and is not
 * refused its search, and is refused a group's neighbors; without it, it is refused for the missing
 * permission. A person's search is the same with or
 * without a role that sees the system's records, and the frontend's key beside a person's token
 * searches as the person.
 */
final class KeySearchTest extends SearchTestCase
{
    use KeyActs;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_key_that_may_search_and_list_people_is_given_the_people_group_alone_in_each_operation(): void
    {
        $person = $this->offered('Ada Quillkey');
        $this->sessionsSource->write($this->ids->next()->value, 'Quillkey pens for beginners');
        $this->rebuilt();
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::SystemSearchView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]));

        $found = $this->search('quillkey', $key)->assertStatus(200);

        $this->assertRespondsAsDeclared($found);
        $found->assertHeader('Cache-Control', 'no-store');
        $this->assertSame(['people'], array_column((array) $found->json('items'), 'group'), 'Only the group whose list permission the key holds.');
        $this->assertSame([$person->public_id], array_column((array) $found->json('items.0.results.items'), 'id'));
        $this->assertSame([$person->public_id], array_column((array) $this->lines(SearchGroup::People, 'quillkey', $key)->assertStatus(200)->json('items'), 'id'));
        $this->assertSame([], $this->lines(SearchGroup::Sessions, 'quillkey', $key)->assertStatus(200)->json('items'), 'No line of a group the key may not list.');
        $this->assertSame(['previous' => null, 'next' => null, 'place' => null, 'totalSize' => null, 'totalSizeIsMore' => false, 'inList' => true], ApiTestCase::withoutTags($this->neighbors($person->public_id, 'quillkey', $key, SearchGroup::People)->assertStatus(200)->json()));
    }

    public function test_a_key_that_may_search_and_list_nothing_is_given_no_group_and_is_refused_each_groups_neighbors(): void
    {
        $person = $this->offered('Ada Quillbare');
        $session = $this->ids->next()->value;
        $this->sessionsSource->write($session, 'Quillbare pens for beginners');
        $this->rebuilt();
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::SystemSearchView]));
        $calls = $this->engine->calls;

        $this->assertSame(['items' => []], ApiTestCase::withoutTags($this->search('quillbare', $key)->assertStatus(200)->json()));
        $this->assertSame([], $this->lines(SearchGroup::People, 'quillbare', $key)->assertStatus(200)->json('items'));
        $this->assertSame([], $this->lines(SearchGroup::Sessions, 'quillbare', $key)->assertStatus(200)->json('items'));
        $this->assertSame($calls, $this->engine->calls, 'No group is asked of the engine for a key that may list none.');
        $hidden = $this->neighbors($person->public_id, 'quillbare', $key, SearchGroup::People)->assertStatus(403);
        $nothing = $this->neighbors($this->unknownId()->value, 'quillbare', $key, SearchGroup::People)->assertStatus(403);
        $this->assertSame('permissionMissing', $hidden->json('error.code'));
        $this->assertSame($hidden->json('error'), $nothing->json('error'), 'A person the key may not be given is refused as one that does not exist is.');
        $this->neighbors($session, 'quillbare', $key, SearchGroup::Sessions)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_key_without_the_permission_to_search_is_refused_for_it_in_each_operation(): void
    {
        $person = $this->offered('Ada Quillnone');
        $this->rebuilt();
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]));

        foreach ([$this->search('quillnone', $key), $this->lines(SearchGroup::People, 'quillnone', $key), $this->neighbors($person->public_id, 'quillnone', $key, SearchGroup::People)] as $refused) {
            $refused->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
    }

    public function test_a_person_s_search_is_the_same_with_or_without_a_role_at_the_view_level_of_the_system(): void
    {
        $this->offered('Ada Quillrole');
        $this->sessionsSource->write($this->ids->next()->value, 'Quillrole pens for beginners');
        $this->rebuilt();
        [, $member] = $this->signedIn();
        [, $viewer] = $this->signedIn([Permission::SystemSearchStateView]);
        [$admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView]);
        $sessions = $this->callers->withPersonalToken($admin, [TokenScope::SystemRead, TokenScope::EventsRead, TokenScope::RolePowers])['headers'];

        $alone = $this->search('quillrole', $member)->assertStatus(200)->json();

        $this->assertSame(['sessions'], array_column((array) $alone['items'], 'group'), 'A member searches events.');
        $this->assertSame($alone, $this->search('quillrole', $viewer)->assertStatus(200)->json(), 'A role that sees only the system records gives no group.');
        $this->assertSame(['sessions'], array_column((array) $this->search('quillrole', $sessions)->assertStatus(200)->json('items'), 'group'), 'A token narrowed to events is asked events alone.');
    }

    public function test_the_frontend_s_key_beside_a_person_s_token_searches_as_the_person(): void
    {
        $this->offered('Ada Quillbeside');
        $this->sessionsSource->write($this->ids->next()->value, 'Quillbeside pens for beginners');
        $this->rebuilt();
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $member] = $this->signedIn();

        $this->assertSame($this->search('quillbeside', $admin)->assertStatus(200)->json(), $this->search('quillbeside', $this->besideFrontendKey($admin))->assertStatus(200)->json());
        $this->assertSame(['people', 'sessions'], array_column((array) $this->search('quillbeside', $admin)->json('items'), 'group'));
        $this->assertSame($this->search('quillbeside', $member)->assertStatus(200)->json(), $this->search('quillbeside', $this->besideFrontendKey($member))->assertStatus(200)->json());
        $this->assertSame(['sessions'], array_column((array) $this->search('quillbeside', $member)->json('items'), 'group'));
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
     * A person of the given name, offered to the source of people.
     *
     * @param  string  $name  Their name.
     */
    private function offered(string $name): Person
    {
        $person = $this->people->person(name: $name);
        $this->peopleSource->offer($person);

        return $person;
    }

    /**
     * A result's neighbors at the first place, as a caller.
     *
     * @param  string  $id  The result's id.
     * @param  string  $words  The words.
     * @param  array<string, string>  $caller  The caller's headers.
     * @param  SearchGroup  $group  The group.
     * @return TestResponse<Response>
     */
    private function neighbors(string $id, string $words, array $caller, SearchGroup $group): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/searchGroups/'.$group->value.'/results/'.$id.'/neighbors?'.http_build_query(['search' => $words, 'at' => 1]), null, $caller);
    }

    /**
     * Write the copy from the sources, as a rebuild does.
     */
    private function rebuilt(): void
    {
        $this->assertIsArray($this->app->make(SearchCopy::class)->rebuild());
    }
}
