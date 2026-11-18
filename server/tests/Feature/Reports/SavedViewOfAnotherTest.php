<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;
use App\Models\Reports\SavedView;
use Illuminate\Support\Facades\DB;

/**
 * Who sees a saved view and who changes it (docs/design.md REP-3, R129, SEC-10, SEC-28), through the
 * whole API layer. Only its maker changes, shares, unshares, renames or removes it. A view its maker
 * shares is listed, to be read, to everyone who may open its report's list, who is refused the
 * permission to change it; a view not shared, and a shared view to one who may not open its list, is
 * answered exactly as an id that names nobody. Nothing of a view changes for anyone but its maker, and
 * each refusal counts one against the caller. A reader is given a shared view without a filter on a
 * field they may not see for everyone, and running it with that filter is refused as the list refuses it.
 */
final class SavedViewOfAnotherTest extends ReportsTestCase
{
    /** What lets a caller open the list of people and keep views of it. */
    private const array OPENS_PEOPLE = [Permission::ReportsReportRun, Permission::MembersPersonList];

    public function test_a_view_not_shared_is_answered_to_another_as_an_unknown_id_and_left_as_it_was(): void
    {
        [, $owner] = $this->signedIn(self::OPENS_PEOPLE);
        [$other, $as] = $this->signedIn([...self::OPENS_PEOPLE, Permission::MembersPersonView]);
        $viewId = $this->made($owner, 'Kept to its maker', ['standing' => 'good'], shared: false);

        $this->assertArrayNotHasKey($viewId, $this->given($as), 'A view not shared is listed to nobody else.');
        $this->assertAnsweredAsNobody($other, $as, $viewId, 'Kept to its maker');
    }

    public function test_a_shared_view_is_listed_to_another_who_may_open_its_list_and_only_its_maker_may_change_it(): void
    {
        [$maker, $owner] = $this->signedIn(self::OPENS_PEOPLE);
        [$other, $as] = $this->signedIn([...self::OPENS_PEOPLE, Permission::MembersPersonView]);
        $viewId = $this->made($owner, 'Shared with the list', ['standing' => 'good'], sort: '-name');
        $before = $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray();
        $audited = DB::table('audit_entries')->count();

        $this->assertAnswersAsDeclared($this->callOperation('GET', '/api/v1/savedViews', null, $as)->assertStatus(200));
        $theirs = $this->given($as)[$viewId];
        $this->assertSame([true, ['standing' => 'good'], '-name', false], [$theirs['shared'], $theirs['parameters'], $theirs['sort'], $theirs['yours']['mayChange']]);
        $this->assertSame(['id' => $maker->public_id, 'name' => $maker->name], $theirs['madeBy'], 'Its maker is named whole to one who may see their name.');
        $this->assertArrayNotHasKey($viewId, $this->given($as, mine: true), 'Asked for their own alone, a reader is not given it.');
        $this->assertTrue($this->given($owner)[$viewId]['yours']['mayChange']);

        foreach (['PATCH' => ['name' => 'Taken over', 'shared' => false], 'DELETE' => null] as $method => $body) {
            $refused = $this->refusals($other);
            $this->callOperation($method, '/api/v1/savedViews/'.$viewId, $body, $as)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'reports.savedView.own');
            $this->assertSame($refused + 1, $this->refusals($other), "{$method} counts one refusal.");
        }
        $this->assertSame($before, $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray(), 'The view is as its maker left it.');
        $this->assertSame($audited, DB::table('audit_entries')->count(), 'Nothing was written.');

        $this->callOperation('PATCH', '/api/v1/savedViews/'.$viewId, ['shared' => false], $owner)->assertStatus(200)->assertJsonPath('shared', false);
        $this->assertArrayNotHasKey($viewId, $this->given($as), 'Once its maker stops sharing it, it is listed to nobody else.');
        $this->assertAnsweredAsNobody($other, $as, $viewId, 'Shared with the list');
        $this->callOperation('PATCH', '/api/v1/savedViews/'.$viewId, ['shared' => true], $owner)->assertStatus(200)->assertJsonPath('shared', true);
        $this->assertArrayHasKey($viewId, $this->given($as));
    }

    public function test_a_shared_view_is_answered_as_an_unknown_id_to_one_who_may_not_open_its_list(): void
    {
        [, $owner] = $this->signedIn(self::OPENS_PEOPLE);
        [$other, $as] = $this->signedIn([Permission::ReportsReportRun, Permission::MoneyInvoiceList]);
        $viewId = $this->made($owner, 'Of a list they cannot open', ['standing' => 'good']);

        $this->assertArrayNotHasKey($viewId, $this->given($as));
        $this->assertAnsweredAsNobody($other, $as, $viewId, 'Of a list they cannot open');
    }

    public function test_a_shared_view_is_reached_neither_by_a_key_nor_by_a_personal_token(): void
    {
        [$maker, $owner] = $this->signedIn(self::OPENS_PEOPLE);
        $viewId = $this->made($owner, 'Not for a key', []);
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $maker);
        $key = $this->key(self::OPENS_PEOPLE);

        $this->callOperation('GET', '/api/v1/savedViews', null, $key)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'By a key'], $key)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/savedViews', null, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'By a personal token'], $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertTrue($this->stored(SavedView::class)->where('public_id', $viewId)->where('name', 'Not for a key')->exists());
    }

    public function test_a_reader_is_given_a_shared_view_without_a_filter_they_may_not_see_and_running_it_with_that_filter_is_refused(): void
    {
        [, $owner] = $this->signedIn([...self::OPENS_PEOPLE, Permission::MoneyPaymentMethodView]);
        [, $as] = $this->signedIn(self::OPENS_PEOPLE);
        $parameters = ['standing' => 'good', 'savedMethod' => 'none'];
        $viewId = $this->made($owner, 'Good and without a card', $parameters);

        $theirs = $this->given($as)[$viewId];
        $this->assertSame(['standing' => 'good'], $theirs['parameters'], 'The filter on what the reader may not see is left out of what they are given.');
        $this->assertSame($parameters, $this->given($owner)[$viewId]['parameters']);
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['parameters' => $parameters], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.paymentMethod.view');
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['parameters' => $theirs['parameters']], $as)->assertStatus(202);
    }

    /**
     * Assert that a caller's change, with good input or bad, and removal of a view are answered exactly
     * as for an id that names nobody, count one refusal each, and leave the view as it was.
     *
     * @param  Person  $other  The caller.
     * @param  array<string, string>  $as  Their headers.
     * @param  string  $viewId  The view.
     * @param  string  $name  Its name, which no answer may hold.
     */
    private function assertAnsweredAsNobody(Person $other, array $as, string $viewId, string $name): void
    {
        $before = $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray();
        $audited = DB::table('audit_entries')->count();
        $calls = [
            'changeSavedView with good input' => ['PATCH', ['name' => 'Taken over', 'parameters' => []]],
            'changeSavedView with bad input' => ['PATCH', ['undeclared' => true]],
            'removeSavedView' => ['DELETE', null],
        ];

        foreach ($calls as $call => [$method, $body]) {
            $refused = $this->refusals($other);
            $theirs = $this->callOperation($method, '/api/v1/savedViews/'.$viewId, $body, $as);
            $afterTheirs = $this->refusals($other);
            $unknown = $this->callOperation($method, '/api/v1/savedViews/'.$this->ids->next()->value, $body, $as);

            $unknown->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->assertSame($unknown->getStatusCode(), $theirs->getStatusCode(), "{$call} is answered with the status of nobody.");
            $this->assertSame($unknown->getContent(), $theirs->getContent(), "{$call} is answered in the words of nobody.");
            $this->assertStringNotContainsString($viewId, (string) $theirs->getContent());
            $this->assertStringNotContainsString($name, (string) $theirs->getContent());
            $this->assertSame([$refused + 1, $afterTheirs + 1], [$afterTheirs, $this->refusals($other)], "{$call} counts one refusal, as an unknown id does.");
        }
        $this->assertSame($before, $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray(), 'The view is as its maker left it.');
        $this->assertSame($audited, DB::table('audit_entries')->count(), 'Nothing was written.');
    }

    /**
     * Save a view of the list of people.
     *
     * @param  array<string, string>  $maker  The maker's headers.
     * @param  string  $name  Its name.
     * @param  array<string, string>  $parameters  Its parameters.
     * @param  bool  $shared  Whether it is shared.
     * @param  ?string  $sort  Its order.
     * @return string Its id.
     */
    private function made(array $maker, string $name, array $parameters, bool $shared = true, ?string $sort = null): string
    {
        $body = ['reportKey' => 'peopleList', 'name' => $name, 'parameters' => $parameters === [] ? new \stdClass : $parameters, 'shared' => $shared, ...($sort === null ? [] : ['sort' => $sort])];

        return (string) $this->callOperation('POST', '/api/v1/savedViews', $body, [...$maker, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
    }

    /**
     * The views a caller is given, every page, by id.
     *
     * @param  array<string, string>  $as  Their headers.
     * @param  bool  $mine  Whether their own alone are asked for.
     * @return array<string, array<string, mixed>>
     */
    private function given(array $as, bool $mine = false): array
    {
        $views = [];
        $cursor = null;
        do {
            $query = http_build_query(array_filter(['mine' => $mine ? 'true' : null, 'cursor' => $cursor, 'limit' => 100]));
            $page = $this->callOperation('GET', '/api/v1/savedViews?'.$query, null, $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                if (is_array($item)) {
                    $views[(string) $item['id']] = $item;
                }
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $views;
    }

    /**
     * How many refusals of a permission are counted against a person.
     *
     * @param  Person  $person  The person calling.
     */
    private function refusals(Person $person): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', 'person:'.$person->public_id)->sum('count');
    }
}
