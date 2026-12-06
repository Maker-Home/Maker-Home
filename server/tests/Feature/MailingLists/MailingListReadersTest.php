<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\MailingListBook;
use App\Support\Api\CursorPager;
use App\Support\MailingLists\MailingListChange;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who reads which mailing lists, and which of their fields (docs/design.md MSG-3, API-25, SEC-14): the one list,
 * asked of every caller against every type of list. A caller who views or manages the lists, by a role live now,
 * a personal token of theirs or a key's grant, is given every list, retired ones and those the import source is
 * in charge of included, each whole; a token its owner narrowed is, only where its choice gives the messages area. Anyone else, a caller with no credential, a member, an admin whose role's
 * powers are not live, a link's token and a key without either permission, is given the lists that take a
 * sign-up and of each only its name, what it is for and that it takes one. The filter keeps what it says, the
 * order holds across a cursor, the list costs the same however many lists it holds but for each list's size,
 * which a caller who reads every list alone is given, and the sign-up is asked under the one list, with the old
 * paths found nowhere.
 *
 * Its test of every caller against every list takes seconds, so it is in the group slow, which the default run
 * leaves out and a landing runs: `mh test phpunit integration --group slow`.
 */
final class MailingListReadersTest extends MailingListsTestCase
{
    /** The statements one call of the list costs a caller who does not read every list, whatever the lists number. */
    private const int LIST_STATEMENTS = 2;

    /** The statements one call of the list costs a caller who reads every list, besides each list's size. */
    private const int LIST_STATEMENTS_FOR_EVERY = 17;

    /** The statements each list's size costs a caller who reads every list. */
    private const int SIZE_STATEMENTS = 3;

    /** The fields every caller is given of a list. */
    private const array FOR_EVERYONE = ['id', 'name', 'description', 'takesSignUps'];

    /** The fields a caller who reads every list is given besides, where the list has them. */
    private const array FOR_EVERY_READER = ['type', 'openToPublic', 'inCharge', 'size', 'createdAt'];

    /** Which lists each caller is given: every one, or those that take a sign-up. */
    private const array TABLE = [
        'nobody' => 'signUps',
        'member' => 'signUps',
        'holder' => 'every',
        'manager' => 'every',
        // A role whose powers are not live gives nothing until the second factor is proven again.
        'lapsedHolder' => 'signUps',
        // A personal token reads as its person does: the holder's, here.
        'personalToken' => 'every',
        // A token its owner narrowed reads every list only where its choice gives the messages area; without
        // it, it reads what anyone may.
        'narrowedTokenWithMessages' => 'every',
        'narrowedTokenWithoutMessages' => 'signUps',
        // The link sent to an address to manage its subscriptions names no person and holds no role.
        'linkToken' => 'signUps',
        'keyView' => 'every',
        'keyManage' => 'every',
        'keyWithout' => 'signUps',
    ];

    #[Group('slow')]
    public function test_each_caller_reads_the_lists_and_fields_they_may(): void
    {
        $lists = $this->world();
        foreach ($this->callers() as $who => $as) {
            $every = self::TABLE[$who] === 'every';
            // The retired lists are given alone where asked, and to a caller who reads every list alone.
            $given = $every ? [...$this->given($as), ...$this->given($as, 'limit=200&retired=true')] : $this->given($as);

            $this->assertSame($every ? array_keys($lists) : ['open'], array_keys(array_intersect(array_map(static fn (MailingList $list): string => $list->public_id, $lists), array_keys($given))), "The lists {$who} is given.");
            foreach ($lists as $what => $list) {
                if (! isset($given[$list->public_id])) {
                    continue;
                }
                $item = $given[$list->public_id];
                $this->assertSame($what === 'open', $item['takesSignUps'], "{$who}: whether {$what} takes a sign-up.");
                $expected = $every ? [...self::FOR_EVERYONE, ...self::FOR_EVERY_READER] : self::FOR_EVERYONE;
                if ($every && $what === 'computed') {
                    array_splice($expected, 5, 0, ['peopleSet']);
                }
                if ($every && $what === 'retired') {
                    $expected[] = 'retiredAt';
                }
                $this->assertSame($expected, array_keys(self::withoutTags($item)), "{$who}: the fields of {$what}.");
            }
        }
    }

    public function test_the_filter_keeps_the_lists_that_take_a_sign_up_or_the_others(): void
    {
        $lists = $this->world();
        $ids = array_map(static fn (MailingList $list): string => $list->public_id, $lists);
        [, $holder] = $this->signedIn([Permission::MessagesMailingListView]);
        $mine = static fn (array $given): array => array_keys(array_intersect($ids, array_keys($given)));

        $this->assertSame(['open'], $mine($this->given($holder, 'takesSignUps=true')));
        $this->assertSame(['closed', 'computed', 'imported'], $mine($this->given($holder, 'takesSignUps=false')));
        $this->assertSame(['retired'], $mine($this->given($holder, 'takesSignUps=false&retired=true')), 'The retired lists alone where asked.');
        $this->callOperation('GET', '/api/v1/mailingLists?retired=true', headers: $this->signedIn()[1])->assertStatus(403)->assertJsonPath('error.permission', Permission::MessagesMailingListView->value);
        $this->assertSame(['open'], $mine($this->given([], 'takesSignUps=true')));
        $this->assertSame([], $mine($this->given([], 'takesSignUps=false')), 'A visitor is given no list that takes no sign-up.');
    }

    public function test_the_order_is_the_first_made_first_across_a_cursor(): void
    {
        $after = $this->after($this->lists->subscribed());
        $made = [];
        foreach (range(1, 3) as $count) {
            $made[] = $this->lists->subscribed()->public_id;
        }
        [, $holder] = $this->signedIn([Permission::MessagesMailingListView]);

        foreach (['holder' => $holder, 'nobody' => []] as $who => $as) {
            $first = $this->callOperation('GET', '/api/v1/mailingLists?limit=2&cursor='.$after, headers: $as)->assertStatus(200);
            $second = $this->callOperation('GET', '/api/v1/mailingLists?limit=2&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);

            $this->assertSame($made, [...array_column((array) $first->json('items'), 'id'), ...array_column((array) $second->json('items'), 'id')], "{$who}: first made first.");
            $this->assertNull($second->json('nextCursor'));
        }
    }

    public function test_the_list_costs_the_same_however_many_lists_it_holds(): void
    {
        [, $holder] = $this->signedIn([Permission::MessagesMailingListView]);
        $after = $this->after($this->lists->subscribed());
        $make = function (int $count): void {
            foreach (range(1, $count) as $made) {
                $this->lists->subscribedTo($this->lists->subscribed());
            }
        };
        $call = fn (array $as, int $count): TestResponse => $this->callOperation('GET', '/api/v1/mailingLists?limit=200&cursor='.$after, headers: $as)->assertStatus(200)->assertJsonCount($count, 'items');
        $make(3);
        $call($holder, 3);
        $call([], 3);
        $fewForVisitor = $this->statementsOf(fn (): TestResponse => $call([], 3));
        $fewForEvery = $this->statementsOf(fn (): TestResponse => $call($holder, 3));
        $make(27);
        $manyForVisitor = $this->statementsOf(fn (): TestResponse => $call([], 30));
        $manyForEvery = $this->statementsOf(fn (): TestResponse => $call($holder, 30));

        $this->assertSame([self::LIST_STATEMENTS, self::LIST_STATEMENTS], [$fewForVisitor, $manyForVisitor], 'A visitor\'s list.');
        $this->assertSame(
            [self::LIST_STATEMENTS_FOR_EVERY + 3 * self::SIZE_STATEMENTS, self::LIST_STATEMENTS_FOR_EVERY + 30 * self::SIZE_STATEMENTS],
            [$fewForEvery, $manyForEvery],
            'The list of every list costs the same but for each list\'s size.',
        );
    }

    public function test_the_sign_up_is_asked_under_the_one_list_and_the_old_paths_are_found_nowhere(): void
    {
        $list = $this->lists->subscribed();
        $key = ['Idempotency-Key' => 'signUp-'.$this->unknownId()->value];

        $this->callOperationFromRead('POST', "/api/v1/mailingLists/{$list->public_id}/subscribe", ['address' => $this->lists->newAddress()], $key)
            ->assertStatus(202)->assertJsonPath('mailingListId', $list->public_id);
        $this->callOperation('GET', '/api/v1/publicMailingLists')->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('POST', "/api/v1/publicMailingLists/{$list->public_id}/subscribe", ['address' => $this->lists->newAddress()], $key)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_signed_in_caller_s_list_is_not_stored_along_the_way(): void
    {
        [, $holder] = $this->signedIn([Permission::MessagesMailingListView]);

        $response = $this->callOperation('GET', '/api/v1/mailingLists', headers: $holder)->assertStatus(200);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * One list of each type, by name: one that takes a sign-up, one not open to the public, a computed one, a
     * retired one, and one the import source is in charge of.
     *
     * @return array<string, MailingList>
     */
    private function world(): array
    {
        $lists = [
            'open' => $this->lists->subscribed(),
            'closed' => $this->lists->subscribed(openToPublic: false),
            'computed' => $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding)),
            'retired' => $this->lists->subscribed(),
            'imported' => $this->lists->inSourceCharge(),
        ];
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(MailingListBook::class)->change($lists['retired'], new MailingListChange(retire: true)));

        return $lists;
    }

    /**
     * A caller of each type, by name.
     *
     * @return array<string, array<string, string>>
     */
    private function callers(): array
    {
        [$holder, $asHolder] = $this->signedIn([Permission::MessagesMailingListView]);
        [$member] = $this->knownMember();
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->give($lapsed['person'], [Permission::MessagesMailingListView]);

        return [
            'nobody' => [],
            'member' => $this->signedIn(person: $member)[1],
            'holder' => $asHolder,
            'manager' => $this->signedIn([Permission::MessagesMailingListCreate, Permission::MessagesMailingListEdit])[1],
            'lapsedHolder' => $lapsed['headers'],
            'personalToken' => $this->signedInWithPersonalToken(person: $holder)[1],
            'narrowedTokenWithMessages' => $this->callers->withPersonalToken($holder, [TokenScope::MessagesRead, TokenScope::RolePowers])['headers'],
            'narrowedTokenWithoutMessages' => $this->callers->withPersonalToken($holder, [TokenScope::MembersRead, TokenScope::RolePowers])['headers'],
            'linkToken' => $this->exchanged($this->lists->manageSecret($this->lists->address())),
            'keyView' => $this->keyHeaders([Permission::MessagesMailingListView]),
            'keyManage' => $this->keyHeaders([Permission::MessagesMailingListCreate, Permission::MessagesMailingListEdit]),
            'keyWithout' => $this->keyHeaders([Permission::MessagesMailingListMemberView]),
        ];
    }

    /**
     * The header of a key alone given some permissions.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string>
     */
    private function keyHeaders(array $permissions): array
    {
        return ['MH-Integration-Key' => KeysAlone::make($this->app, $this->people, $permissions)->text->text()];
    }

    /**
     * Every list a caller is given, page by page, by id, in the order given.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  The query besides the cursor.
     * @return array<string, array<string, mixed>>
     */
    private function given(array $as, string $query = 'limit=200'): array
    {
        $given = [];
        $cursor = null;
        do {
            /** @var TestResponse<Response> $page */
            $page = $this->callOperation('GET', '/api/v1/mailingLists?'.$query.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $given[(string) $item['id']] = (array) $item;
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $given;
    }

    /**
     * The cursor of a page that starts after a list, as the list's own page would give it, so a test reads the
     * lists it made after it and none that other tests left.
     *
     * @param  MailingList  $list  The list.
     */
    private function after(MailingList $list): string
    {
        return urlencode($this->app->make(CursorPager::class)->seal(new Cursor(['id' => $list->id])));
    }

    /**
     * How many statements some work runs against the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
