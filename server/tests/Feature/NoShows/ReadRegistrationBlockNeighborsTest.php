<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\NoShows\ListRegistrationBlocksRequest;
use App\Http\Requests\NoShows\ReadRegistrationBlockNeighborsRequest;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * readRegistrationBlockNeighbors (docs/design.md ADM-1, EVT-21, R129, SEC-10, SEC-28): a block's place in the
 * list of blocks from registering under the list's own filters, the newest made first. The blocks on either
 * side are those beside it on the list's own pages, each named by what the list's row shows of it, its
 * person's name and the missed class; every type of caller the list answers steps through it, across a page; a
 * block the filters keep out holds its place; a caller who holds the list's permission alone steps through
 * every block, whoever its person is, since a block is read by its own permission; every caller the list
 * refuses is refused in the same words and counted the same, and an id that names nothing as reading it is;
 * and the call takes the list's filters and nothing else. Each
 * test makes blocks by missed classes, so each takes more than two seconds.
 */
#[Group('slow')]
final class ReadRegistrationBlockNeighborsTest extends RegistrationBlocksTestCase
{
    /** What a caller of the list holds: its permission and every person's name. */
    private const array LIST = [Permission::EventsRegistrationBlockView, Permission::MembersPersonView];

    /**
     * Call an operation, forgetting the form requests of the list and its read after it.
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
        foreach ([ListRegistrationBlocksRequest::class, ReadRegistrationBlockNeighborsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    public function test_the_blocks_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $made = $this->blocks(3);
        [, $as] = $this->signedIn(self::LIST);

        $walked = $this->assertStepsAsListed('/api/v1/registrationBlocks', $this->path(...), $as, $this->ids($made), 'a reader');

        $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 3), 'The newest first.');
        $listed = (array) $this->callOperation('GET', '/api/v1/registrationBlocks?limit=3', headers: $as)->assertStatus(200)->json('items');
        $placed = $this->callOperation('GET', $this->path($made[1]->public_id), headers: $as)->assertStatus(200);
        $this->assertSame([self::rowName((array) $listed[0]), self::rowName((array) $listed[2])], [$placed->json('previous.name'), $placed->json('next.name')], 'A neighbor is named by its person and its missed class, as the list\'s row shows them.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_for_every_type_of_caller_the_list_answers_each_blocks_neighbors_are_the_rows_beside_it_on_every_page(): void
    {
        $made = $this->blocks(3);
        [$reader, $asReader] = $this->signedIn(self::LIST);
        $callers = [
            'a role that gives the list' => $asReader,
            'a personal token of that person' => $this->signedInWithPersonalToken(person: $reader)[1],
            'an integration key given the list' => $this->keyWith(self::LIST),
            'a person who may decide the blocks too' => $this->decider(),
        ];

        foreach ($callers as $who => $headers) {
            $walked = $this->assertStepsAsListed('/api/v1/registrationBlocks', $this->path(...), $headers, $this->ids($made), $who);
            $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 3), "{$who} steps through the blocks the list gives them, across a page.");
        }
    }

    public function test_a_block_the_filters_keep_out_holds_its_place(): void
    {
        [$first, $approved, $last] = $this->blocks(3);
        $this->approve($approved, $this->decider())->assertStatus(200);
        [, $as] = $this->signedIn(self::LIST);
        $query = '?status=pending';

        $walked = $this->assertStepsAsListed('/api/v1/registrationBlocks'.$query, fn (string $id): string => $this->path($id).$query, $as, [$last->public_id, $first->public_id], 'the waiting blocks');
        $left = $this->callOperation('GET', $this->path($approved->public_id).$query, headers: $as)->assertStatus(200);

        $this->assertNotContains($approved->public_id, $walked);
        $this->assertSame([$last->public_id, $first->public_id, false, null], [$left->json('previous.id'), $left->json('next.id'), $left->json('inList'), $left->json('place')], 'A block approved keeps its place among the waiting ones.');
        $person = $this->callOperation('GET', $this->path($first->public_id).'?personId='.$this->personOf($first)->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([null, null, 1, 1], [$person->json('previous'), $person->json('next'), $person->json('place'), $person->json('totalSize')], 'Kept to one person, the list holds that person\'s block alone.');
        $nobody = $this->callOperation('GET', $this->path($first->public_id).'?personId='.$this->unknownId()->value, headers: $as)->assertStatus(200);
        $this->assertSame([null, null, 0, false], [$nobody->json('previous'), $nobody->json('next'), $nobody->json('totalSize'), $nobody->json('inList')], 'Kept to a person on no record, the list holds nothing.');
    }

    public function test_a_caller_who_holds_the_lists_permission_alone_steps_through_every_block_whoever_its_person_is(): void
    {
        $made = $this->blocks(3);
        [, $own] = $this->signedIn([Permission::EventsRegistrationBlockView], person: $this->personOf($made[0]));

        $walked = $this->assertStepsAsListed('/api/v1/registrationBlocks', $this->path(...), $own, $this->ids($made), 'the list\'s permission alone');

        $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 3), 'Another person\'s block is a neighbor and counted, as the list gives it.');
        $placed = $this->callOperation('GET', $this->path($made[1]->public_id), headers: $own)->assertStatus(200);
        $this->assertSame([$this->personOf($made[2])->public_id, $this->personOf($made[0])->public_id], [$this->read($made[2], $own)->json('person.id'), $this->read($made[0], $own)->json('person.id')]);
        $this->assertNotSame('', (string) $placed->json('previous.name'), 'A neighbor is named by its person, whoever they are.');
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        [$block] = $this->blocks(1);
        [$reader] = $this->signedIn(self::LIST);
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->give($lapsed['person'], self::LIST);
        $callers = [
            'no credential' => [],
            'the blocked person themselves' => $this->signedIn(person: $this->personOf($block))[1],
            'an admin who holds no permission of the list' => $this->signedIn([Permission::MembersPersonView])[1],
            'a personal token whose person holds nothing' => $this->signedInWithPersonalToken()[1],
            'an integration key given another list' => $this->keyWith([Permission::EventsNoShowAppealView, Permission::MembersPersonView]),
            'an admin whose powers are not live' => $lapsed['headers'],
            'a personal token narrowed to reading money, of a person the list answers' => $this->callers->withPersonalToken($reader, [TokenScope::MoneyRead, TokenScope::RolePowers])['headers'],
        ];

        foreach (['', '?status=pending,active'] as $query) {
            foreach ($callers as $who => $headers) {
                $before = $this->refusalsCounted();
                $listed = $this->callOperation('GET', '/api/v1/registrationBlocks'.$query, headers: $headers);
                $countedByList = $this->refusalsCounted() - $before;
                $placed = $this->callOperation('GET', $this->path($block->public_id).$query, headers: $headers);

                $this->assertNotSame(200, $listed->getStatusCode(), "{$who}: the list refuses them.");
                $this->assertSame([$listed->getStatusCode(), $listed->json('error')], [$placed->getStatusCode(), $placed->json('error')], "{$who}: refused in the list's words.");
                $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
                $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
            }
        }
    }

    public function test_the_paths_block_is_answered_as_reading_it_answers_it_and_an_id_that_names_nothing_is_refused_as_reading_one(): void
    {
        [$block] = $this->blocks(1);
        [, $own] = $this->signedIn([Permission::EventsRegistrationBlockView]);
        $unknown = $this->unknownId()->value;

        $this->read($block, $own)->assertStatus(200);
        $this->callOperation('GET', $this->path($block->public_id), headers: $own)->assertStatus(200)->assertJsonPath('inList', true);
        $before = $this->refusalsCounted();
        $read = $this->read($unknown, $own)->assertStatus(404);
        $countedByRead = $this->refusalsCounted() - $before;
        $placed = $this->callOperation('GET', $this->path($unknown), headers: $own);

        $this->assertSame([$read->getStatusCode(), $read->json()], [$placed->getStatusCode(), $placed->json()], 'An id that names nothing is refused as reading it is.');
        $this->assertSame($countedByRead, $this->refusalsCounted() - $before - $countedByRead, 'And counted as reading it is.');
    }

    public function test_an_unknown_block_is_not_found_and_the_read_takes_the_lists_filters_alone(): void
    {
        [$block] = $this->blocks(1);
        [, $as] = $this->signedIn(self::LIST);

        $this->callOperation('GET', $this->path($this->unknownId()->value), headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'sort' => 'id', 'undeclared' => '1', 'status' => 'waiting', 'personId' => 'x'] as $field => $value) {
            $this->callOperation('GET', $this->path($block->public_id)."?{$field}={$value}", headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk the list from its start, two to a page, and hold each block given to its place: the rows on either
     * side, its place, the list's total, and an answer that is not stored. The walk stops at the page that
     * passes a block not given, so the blocks are the newest of the list, or it walks the whole list.
     *
     * @param  string  $list  The list's path, with its filters from `?` where any.
     * @param  \Closure(string): string  $neighbors  The read's path, with the same filters, for a block's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $ids  The blocks' ids.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(string $list, \Closure $neighbors, array $headers, array $ids, string $case): array
    {
        $joiner = str_contains($list, '?') ? '&' : '?';
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.$joiner.'limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $passed = false;
            foreach ((array) $page->json('items') as $item) {
                $id = (string) ((array) $item)['id'];
                $walked[] = $id;
                $passed = $passed || ! in_array($id, $ids, true);
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) && ! $passed ? $next : null;
        } while ($cursor !== null);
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
     * Blocks that wait, each of a person of its own, the oldest first.
     *
     * @param  int  $count  How many.
     * @return list<RegistrationBlock>
     */
    private function blocks(int $count): array
    {
        $made = [];
        for ($block = 0; $block < $count; $block++) {
            $made[] = $this->waitingBlock()[1];
        }

        return $made;
    }

    /**
     * The person a block holds back.
     *
     * @param  RegistrationBlock  $block  The block.
     */
    private function personOf(RegistrationBlock $block): Person
    {
        return $this->stored(Person::class)->where('id', $block->personKey())->sole();
    }

    /**
     * What a row of the list shows of a block, as a neighbor is named.
     *
     * @param  array<array-key, mixed>  $row  The row as the list answers it.
     */
    private static function rowName(array $row): string
    {
        $person = (array) $row['person'];
        $registration = (array) $row['registration'];

        return ((string) $person['name']).', '.((string) $registration['event']['name']);
    }

    /**
     * The read's path for a block.
     *
     * @param  string  $id  The block's id.
     */
    private function path(string $id): string
    {
        return '/api/v1/registrationBlocks/'.$id.'/neighbors';
    }

    /**
     * The ids of some blocks.
     *
     * @param  list<RegistrationBlock>  $blocks  The blocks.
     * @return list<string>
     */
    private function ids(array $blocks): array
    {
        return array_map(static fn (RegistrationBlock $block): string => $block->public_id, $blocks);
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them and
     * may give a key that reads personal data.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyWith(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => $this->fixture->day(30).'T00:00:00Z',
        ], $admin);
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
