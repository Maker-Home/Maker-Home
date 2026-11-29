<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\IntegrationKeys\ReadIntegrationKeyNeighborsRequest;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readIntegrationKeyNeighbors (docs/design.md ADM-1, INT-14): a key's place in the list of integration keys,
 * the newest first, as listing the keys gives it under the same filters. The keys on either side are those
 * beside it on the list's own pages, with its place and the list's total, each named by its name and by
 * nothing of its value; a key the filter leaves out keeps its place between the keys it keeps and is not in
 * the list; every caller the list answers steps through it, a personal token and an integration key as a
 * person holding the permission does; every caller the list refuses is refused here in the same words and
 * counted the same; and the call is refused for an id that names no key and for a field of a page.
 */
final class ReadIntegrationKeyNeighborsTest extends IntegrationKeysTestCase
{
    /**
     * Call an operation, as the base class does, the neighbors' form request forgotten after each call too.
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
        $this->app->forgetInstance(ReadIntegrationKeyNeighborsRequest::class);

        return $response;
    }

    public function test_the_keys_on_either_side_are_those_beside_it_on_the_lists_own_pages_under_the_same_filter(): void
    {
        $admin = $this->admin();
        $first = $this->makeKey($admin['headers'], [Permission::SystemRoleView->value]);
        $revoked = $this->makeKey($admin['headers'], [Permission::SystemRoleView->value]);
        $last = $this->makeKey($admin['headers'], [Permission::SystemRoleView->value]);
        $keys = $this->app->make(IntegrationKeyService::class);
        $revokedKey = $keys->find($revoked['id']);
        $this->assertNotNull($revokedKey);
        $keys->revoke($revokedKey);
        $viewer = $this->admin([Permission::SystemIntegrationKeyView])['headers'];

        $walked = $this->assertStepsAsListed($viewer, [$first['id'], $revoked['id'], $last['id']], '', 'no filter');
        $kept = $this->assertStepsAsListed($viewer, [$first['id'], $last['id']], 'revoked=false', 'only keys not revoked');

        $this->assertSame([$last['id'], $revoked['id'], $first['id']], array_slice($walked, 0, 3), 'The newest first, a revoked key among them.');
        $this->assertSame([$last['id'], $first['id']], array_slice($kept, 0, 2), 'The filter leaves the revoked key out.');
        $out = $this->neighborsOf($revoked['id'], $viewer, 'revoked=false')->assertStatus(200);
        $this->assertSame([$last['id'], $first['id'], null, false], [$out->json('previous.id'), $out->json('next.id'), $out->json('place'), $out->json('inList')], 'A key the filter leaves out keeps its place between the keys it keeps.');
        $middle = $this->neighborsOf($revoked['id'], $viewer)->assertStatus(200);
        $names = array_map(fn (string $id): mixed => $this->callOperation('GET', '/api/v1/integrationKeys/'.$id, headers: $viewer)->json('name'), [$last['id'], $first['id']]);
        $this->assertSame($names, [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its name, as reading the key gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $middle->json('previous')), 'A neighbor carries its id, its tag and its name, and nothing else.');
        foreach ([$first, $last] as $made) {
            $this->assertStringNotContainsString(substr($made['key'], -16), (string) $middle->getContent(), 'Nothing of a key\'s value is in the answer.');
        }
    }

    public function test_every_type_of_caller_the_list_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $admin = $this->admin();
        // The keys that call are made first, so the keys stepped through are the newest.
        $asKey = $this->withKey($this->makeKey($admin['headers'], [Permission::SystemIntegrationKeyView->value])['key']);
        $keyWithout = $this->withKey($this->makeKey($admin['headers'], [Permission::SystemRoleView->value])['key']);
        $made = [$this->makeKey($admin['headers'], [Permission::SystemRoleView->value])['id'], $this->makeKey($admin['headers'], [Permission::SystemRoleView->value])['id']];
        $viewer = $this->admin([Permission::SystemIntegrationKeyView]);
        $answered = [
            'a role that gives the permission' => $viewer['headers'],
            'a personal token of that person' => $this->callers->withPersonalToken($viewer['person'])['headers'],
            'an integration key given the permission' => $asKey,
        ];
        foreach ($answered as $who => $headers) {
            $walked = $this->assertStepsAsListed($headers, $made, '', $who);
            $this->assertSame(array_reverse($made), array_slice($walked, 0, 2), "{$who} steps through the keys the list gives them.");
        }

        $narrowed = $this->callers->withPersonalToken($viewer['person'], [TokenScope::MembersRead, TokenScope::RolePowers])['headers'];
        $refused = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->admin([Permission::SystemRoleView])['headers'], 403],
            'a person who may only make keys' => [$this->admin([Permission::SystemIntegrationKeyCreate])['headers'], 403],
            'a personal token whose person lacks it' => [$this->callers->withPersonalToken()['headers'], 403],
            'an integration key without it' => [$keyWithout, 403],
            'a personal token narrowed to reading members, of a person who holds the permission' => [$narrowed, 403],
        ];
        foreach ($refused as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/integrationKeys', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($made[0], $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
        $this->neighborsOf($made[0], [])->assertJsonPath('error.code', 'noCredential');
        $this->neighborsOf($made[0], $this->admin([Permission::SystemRoleView])['headers'])->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.integrationKey.view');
    }

    public function test_an_unknown_key_is_not_found_and_the_read_takes_the_lists_filters_alone(): void
    {
        $admin = $this->admin();
        $key = $this->makeKey($admin['headers'], [Permission::SystemRoleView->value])['id'];
        $viewer = $this->admin([Permission::SystemIntegrationKeyView])['headers'];
        $path = '/api/v1/integrationKeys/'.$key.'/neighbors';

        $this->callOperation('GET', '/api/v1/integrationKeys/'.$this->ids->next()->value.'/neighbors', headers: $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'revoked' => 'maybe'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}", headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        foreach (['quiet=false', 'readsPersonalData=false', 'outlivesMaker=false'] as $filter) {
            $this->neighborsOf($key, $viewer, $filter)->assertStatus(200)->assertJsonPath('inList', true);
        }
    }

    /**
     * Walk the list from its start, two to a page, under a filter, until the page that passes the keys given,
     * and hold each of them to its place: the rows on either side, its place, the list's total, and an answer
     * that is not stored. The keys are the newest, so the list starts with them.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $keys  The keys' ids, the oldest first, each kept by the filter.
     * @param  string  $filter  The filter, as a query; empty for none.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(array $headers, array $keys, string $filter, string $case): array
    {
        $and = $filter === '' ? '' : '&'.$filter;
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/integrationKeys?limit=2'.$and.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $passed = false;
            foreach ((array) $page->json('items') as $item) {
                $id = (string) ((array) $item)['id'];
                $walked[] = $id;
                $passed = $passed || ! in_array($id, $keys, true);
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) && ! $passed ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', '/api/v1/integrationKeys?limit=1&returnTotalSize=true'.$and, headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($keys as $key) {
            $place = array_search($key, $walked, true);
            $this->assertIsInt($place, "{$case}: {$key} is listed.");
            $placed = $this->neighborsOf($key, $headers, $filter)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$key}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$key}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$key}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * A key's place.
     *
     * @param  string  $keyId  The key's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filter  The list's filter, as a query; empty for none.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $keyId, array $headers, string $filter = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/integrationKeys/'.$keyId.'/neighbors'.($filter === '' ? '' : '?'.$filter), headers: $headers);
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
