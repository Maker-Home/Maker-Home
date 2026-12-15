<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Certifications\ReadCertificationNeighborsRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readCertificationNeighbors (docs/design.md ADM-1, CERT-1, PRM-5, SEC-28): a certification's place in the list
 * of certifications under the list's own search and filters, by name. The certifications on either side are
 * those beside it on the list's own pages, each named by its name as the list's row names it; every type of
 * caller the list answers steps through it, across a page; one the filters keep out holds its place; a caller
 * whose role is limited to an area, or to a program, steps through the certifications the list gives them
 * alone; every caller the list refuses is refused in the same words and counted the same; the path's
 * certification is refused as reading it refuses it, and an unknown one is answered as reading it is; and the
 * call takes the list's search and filters and nothing else.
 */
final class ReadCertificationNeighborsTest extends CertificationsTestCase
{
    /**
     * Call an operation, as the base class does, forgetting the read's form request after it.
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
        $this->app->forgetInstance(ReadCertificationNeighborsRequest::class);

        return $response;
    }

    public function test_the_certifications_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $keeper = $this->keeper();
        $word = $this->word();
        $made = $this->named($keeper['headers'], $word, ['C', 'A', 'B']);
        $search = '?search='.$word;

        $walked = $this->assertStepsAsListed('/api/v1/certifications'.$search, fn (string $id): string => $this->path($id).$search, $keeper['headers'], $made, 'a keeper');

        $this->assertSame([$made[1], $made[2], $made[0]], $walked, 'By name.');
        $listed = (array) $this->callOperation('GET', '/api/v1/certifications'.$search, headers: $keeper['headers'])->assertStatus(200)->json('items');
        $placed = $this->callOperation('GET', $this->path($made[2]).$search, headers: $keeper['headers'])->assertStatus(200);
        $this->assertSame([((array) $listed[0])['name'], ((array) $listed[2])['name']], [$placed->json('previous.name'), $placed->json('next.name')], 'A neighbor is named as the list\'s row names it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_for_every_type_of_caller_the_list_answers_each_certifications_neighbors_are_the_rows_beside_it_on_every_page(): void
    {
        $keeper = $this->keeper();
        $made = $this->named($keeper['headers'], $this->word(), ['A', 'B', 'C']);
        $callers = [
            'a role that gives the list' => $keeper['headers'],
            'a personal token of that person' => $this->callers->withPersonalToken($keeper['person'])['headers'],
            'an integration key given the list' => $this->keyWith([Permission::CertificationsCertificationView]),
        ];

        foreach ($callers as $who => $headers) {
            $walked = $this->assertStepsAsListed('/api/v1/certifications', $this->path(...), $headers, $made, $who);
            $at = (int) array_search($made[0], $walked, true);
            $this->assertSame($made, array_slice($walked, $at, 3), "{$who} steps through the certifications the list gives them, across a page.");
        }
    }

    public function test_a_certification_the_filters_keep_out_holds_its_place(): void
    {
        $keeper = $this->keeper();
        $word = $this->word();
        $first = $this->certification($keeper['headers'], ['name' => "{$word} A kept"]);
        $left = $this->certification($keeper['headers'], ['name' => "{$word} B"]);
        $last = $this->certification($keeper['headers'], ['name' => "{$word} C kept"]);
        $search = '?search='.urlencode("{$word} kept");

        $walked = $this->assertStepsAsListed('/api/v1/certifications'.$search, fn (string $id): string => $this->path($id).$search, $keeper['headers'], [$first, $last], 'the search');
        $placed = $this->callOperation('GET', $this->path($left).$search, headers: $keeper['headers'])->assertStatus(200);

        $this->assertSame([$first, $last], $walked);
        $this->assertSame([$first, $last, false, null, 2], [$placed->json('previous.id'), $placed->json('next.id'), $placed->json('inList'), $placed->json('place'), $placed->json('totalSize')], 'A certification the search keeps out keeps its place by its name.');
    }

    public function test_a_caller_whose_role_is_limited_to_an_area_or_a_program_steps_through_what_the_list_gives_them_alone(): void
    {
        $keeper = $this->keeper();
        $shop = $this->area($keeper['headers']);
        $inside = $this->area($keeper['headers'], $shop);
        $elsewhere = $this->area($keeper['headers']);
        $program = $this->program();
        $word = $this->word();
        $ours = $this->certification($keeper['headers'], ['name' => "{$word} A", 'areaId' => $shop]);
        $theirs = $this->certification($keeper['headers'], ['name' => "{$word} B", 'areaId' => $elsewhere]);
        $nobodys = $this->certification($keeper['headers'], ['name' => "{$word} C"]);
        $oursInside = $this->certification($keeper['headers'], ['name' => "{$word} D", 'areaId' => $inside]);
        $taught = $this->certification($keeper['headers'], ['name' => "{$word} E", 'programId' => $program]);
        $search = '?search='.$word;
        $steward = $this->limited(HoldingLimitType::Area, $shop);
        $instructor = $this->limited(HoldingLimitType::Program, $program);

        $walked = $this->assertStepsAsListed('/api/v1/certifications'.$search, fn (string $id): string => $this->path($id).$search, $steward['headers'], [$ours, $oursInside], 'a steward of the area');
        $this->assertEqualsCanonicalizing([$ours, $oursInside], $walked, 'The steward steps through the certifications of their area and the areas inside it alone, in the list\'s order by area.');
        $this->assertSame([$taught], $this->assertStepsAsListed('/api/v1/certifications'.$search, fn (string $id): string => $this->path($id).$search, $instructor['headers'], [$taught], 'an instructor of the program'));
        $everyone = $this->assertStepsAsListed('/api/v1/certifications'.$search, fn (string $id): string => $this->path($id).$search, $keeper['headers'], [$ours, $theirs, $nobodys, $oursInside, $taught], 'a keeper');
        $this->assertSame($nobodys, $everyone[0], 'The whole organization\'s come first.');
        $this->assertEqualsCanonicalizing([$ours, $theirs, $nobodys, $oursInside, $taught], $everyone);
        foreach ([$theirs, $nobodys, $taught] as $hidden) {
            $read = $this->callOperation('GET', '/api/v1/certifications/'.$hidden, headers: $steward['headers']);
            $this->assertNotSame(200, $read->getStatusCode(), 'The steward may not read one outside their area.');
            $placed = $this->callOperation('GET', $this->path($hidden).$search, headers: $steward['headers']);
            $this->assertSame([$read->getStatusCode(), $read->json()], [$placed->getStatusCode(), $placed->json()], 'One outside their area is refused as reading it is.');
        }
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $keeper = $this->keeper();
        $certification = $this->certification($keeper['headers']);
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->grantPermissions($lapsed['person'], [Permission::CertificationsCertificationView]);
        $nobody = $this->callers->admin();
        $callers = [
            'no credential' => [],
            'an admin who holds no permission of the list' => $nobody['headers'],
            'a personal token whose person holds nothing' => $this->callers->withPersonalToken()['headers'],
            'an integration key given another list' => $this->keyWith([Permission::MembersPersonView]),
            'an admin whose powers are not live' => $lapsed['headers'],
            'a personal token narrowed to reading money, of a person the list answers' => $this->callers->withPersonalToken($keeper['person'], [TokenScope::MoneyRead, TokenScope::RolePowers])['headers'],
        ];

        foreach (['', '?carriesPermissions=false'] as $query) {
            foreach ($callers as $who => $headers) {
                $before = $this->refusalsCounted();
                $listed = $this->callOperation('GET', '/api/v1/certifications'.$query, headers: $headers);
                $countedByList = $this->refusalsCounted() - $before;
                $placed = $this->callOperation('GET', $this->path($certification).$query, headers: $headers);

                $this->assertNotSame(200, $listed->getStatusCode(), "{$who}: the list refuses them.");
                $this->assertSame([$listed->getStatusCode(), $listed->json('error')], [$placed->getStatusCode(), $placed->json('error')], "{$who}: refused in the list's words.");
                $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
                $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
            }
        }
    }

    public function test_the_paths_certification_is_refused_as_reading_it_refuses_it_and_an_unknown_one_as_reading_it_is(): void
    {
        $keeper = $this->keeper();
        $shop = $this->area($keeper['headers']);
        $elsewhere = $this->certification($keeper['headers'], ['areaId' => $this->area($keeper['headers'])]);
        $steward = $this->limited(HoldingLimitType::Area, $shop);
        $unknown = $this->ids->next()->value;

        foreach ([$elsewhere, $unknown] as $id) {
            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', '/api/v1/certifications/'.$id, headers: $steward['headers']);
            $countedByRead = $this->refusalsCounted() - $before;
            $placed = $this->callOperation('GET', $this->path($id), headers: $steward['headers']);

            $this->assertNotSame(200, $read->getStatusCode());
            $this->assertSame([$read->getStatusCode(), $read->json()], [$placed->getStatusCode(), $placed->json()], 'Refused as reading it refuses it.');
            $this->assertSame($countedByRead, $this->refusalsCounted() - $before - $countedByRead, 'Counted as reading it is.');
        }
    }

    public function test_an_unknown_certification_is_not_found_and_the_read_takes_the_lists_search_and_filters_alone(): void
    {
        $keeper = $this->keeper();
        $certification = $this->certification($keeper['headers']);

        $this->callOperation('GET', $this->path($this->ids->next()->value), headers: $keeper['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'sort' => 'name', 'undeclared' => '1', 'search' => 'a', 'requiredToEnter' => 'maybe', 'carriesPermissions' => 'maybe'] as $field => $value) {
            $this->callOperation('GET', $this->path($certification)."?{$field}={$value}", headers: $keeper['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk the list from its start, two to a page, and hold each certification given to its place: the rows on
     * either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  string  $list  The list's path, with its search and filters from `?` where any.
     * @param  \Closure(string): string  $neighbors  The read's path, with the same search and filters, for a certification's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $ids  The certifications' ids.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(string $list, \Closure $neighbors, array $headers, array $ids, string $case): array
    {
        $joiner = str_contains($list, '?') ? '&' : '?';
        $walked = [];
        $pages = 0;
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.$joiner.'limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $pages++;
            foreach ((array) $page->json('items') as $item) {
                $walked[] = (string) ((array) $item)['id'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        if (count($ids) > 2) {
            $this->assertGreaterThan(1, $pages, "{$case}: the walk crosses a page.");
        }
        $total = (int) $this->callOperation('GET', $list.$joiner.'limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($ids as $id) {
            $place = array_search($id, $walked, true);
            $this->assertIsInt($place, "{$case}: {$id} is listed.");
            $placed = $this->callOperation('GET', $neighbors($id), headers: $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$id}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$id}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$id}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * Certifications named by a word of the test's own and a letter each, in the order given.
     *
     * @param  array<string, string>  $as  The headers of who defines them.
     * @param  string  $word  The word.
     * @param  list<string>  $letters  The letters.
     * @return list<string> Their ids, in the order given.
     */
    private function named(array $as, string $word, array $letters): array
    {
        return array_map(fn (string $letter): string => $this->certification($as, ['name' => "{$word} {$letter}"]), $letters);
    }

    /**
     * A word of the test's own, which no other certification's name holds.
     */
    private function word(): string
    {
        return 'W'.strtolower(substr($this->ids->next()->value, 0, 10));
    }

    /**
     * The read's path for a certification.
     *
     * @param  string  $id  The certification's id.
     */
    private function path(string $id): string
    {
        return '/api/v1/certifications/'.$id.'/neighbors';
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyWith(array $permissions): array
    {
        $admin = $this->callers->admin();
        $this->grantPermissions($admin['person'], [Permission::SystemIntegrationKeyCreate, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => $this->day(30).'T00:00:00Z',
        ], $admin['headers']);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
