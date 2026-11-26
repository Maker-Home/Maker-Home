<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportPeriodType;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Reports\SavedView;
use App\Services\Permissions\RoleGrantService;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportSort;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Reports\SampleReport;
use Tests\Support\Reports\SortedSampleReport;

/**
 * Who sees a saved view and who changes it (docs/design.md REP-3, R129, SEC-10, SEC-28), through the
 * whole API layer. Only its maker changes, shares, unshares, renames or removes it. A view its maker
 * shares is listed, to be read, to everyone who could open its report's list, by every permission the
 * list asks, who is refused the permission to change it; a view not shared, and a shared view to one who
 * may not open its list, is answered exactly as an id that names nobody. Nothing of a view changes for
 * anyone but its maker, and each refusal counts one against the caller; a maker who may no longer run
 * its report changes nothing of it either, and may still remove it. A shared view with a filter or an
 * order the reader may not use is not listed to them, and running it so is refused as the list refuses
 * it; a parameter or an order its report no longer declares is given to nobody.
 */
final class SavedViewOfAnotherTest extends ReportsTestCase
{
    /** What lets a caller run the list of people's report, filter it by standing, and keep views of it. */
    private const array OPENS_PEOPLE = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersMembershipView];

    /** What lets a caller open the list of people itself, which asks to see every name. */
    private const array READS_PEOPLE = [...self::OPENS_PEOPLE, Permission::MembersPersonView];

    public function test_a_view_not_shared_is_answered_to_another_as_an_unknown_id_and_left_as_it_was(): void
    {
        [, $owner] = $this->signedIn(self::OPENS_PEOPLE);
        [$other, $as] = $this->signedIn(self::READS_PEOPLE);
        $viewId = $this->made($owner, 'Kept to its maker', ['standing' => 'good'], shared: false);

        $this->assertArrayNotHasKey($viewId, $this->given($as), 'A view not shared is listed to nobody else.');
        $this->assertAnsweredAsNobody($other, $as, $viewId, 'Kept to its maker');
    }

    public function test_a_shared_view_is_listed_to_another_who_may_open_its_list_and_only_its_maker_may_change_it(): void
    {
        [$maker, $owner] = $this->signedIn(self::OPENS_PEOPLE);
        [$other, $as] = $this->signedIn(self::READS_PEOPLE);
        $viewId = $this->made($owner, 'Shared with the list', ['standing' => 'good'], sort: '-displayName');
        $before = $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray();
        $audited = DB::table('audit_entries')->count();

        $this->assertAnswersAsDeclared($this->callOperation('GET', '/api/v1/savedViews', null, $as)->assertStatus(200));
        $theirs = $this->given($as)[$viewId];
        $this->assertSame([true, ['standing' => 'good'], '-displayName', false], ApiTestCase::withoutTags([$theirs['shared'], $theirs['parameters'], $theirs['sort'], $theirs['yours']['mayChange']]));
        $this->assertSame(['id' => $maker->public_id, 'name' => $maker->display_name], ApiTestCase::withoutTags($theirs['madeBy']), 'Its maker is named whole to one who may see their name.');
        $this->assertArrayNotHasKey($viewId, $this->given($as, mine: true), 'Asked for their own alone, a reader is not given it.');
        $this->assertTrue($this->given($owner)[$viewId]['yours']['mayChange']);

        foreach ([['PATCH', ['name' => 'Taken over', 'shared' => false], 'reports.savedView.mine.edit'], ['DELETE', null, 'reports.savedView.mine.delete']] as [$method, $body, $permission]) {
            $refused = $this->refusals($other);
            $this->callOperation($method, '/api/v1/savedViews/'.$viewId, $body, $as)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $permission);
            $this->assertSame($refused + 1, $this->refusals($other), "{$method} counts one refusal.");
        }
        $this->assertSame($before, $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray(), 'The view is as its maker left it.');
        $this->assertSame($audited, DB::table('audit_entries')->count(), 'Nothing was written.');

        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['shared' => false], $owner)->assertStatus(200)->assertJsonPath('shared', false);
        $this->assertArrayNotHasKey($viewId, $this->given($as), 'Once its maker stops sharing it, it is listed to nobody else.');
        $this->assertAnsweredAsNobody($other, $as, $viewId, 'Shared with the list');
        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['shared' => true], $owner)->assertStatus(200)->assertJsonPath('shared', true);
        $this->assertArrayHasKey($viewId, $this->given($as));
    }

    public function test_a_shared_view_is_answered_as_an_unknown_id_to_one_who_may_not_open_its_list(): void
    {
        [, $owner] = $this->signedIn(self::OPENS_PEOPLE);
        [$other, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyInvoiceView]);
        $viewId = $this->made($owner, 'Of a list they cannot open', ['standing' => 'good']);

        $this->assertArrayNotHasKey($viewId, $this->given($as));
        $this->assertAnsweredAsNobody($other, $as, $viewId, 'Of a list they cannot open');
    }

    public function test_a_shared_view_is_reached_neither_by_a_key_nor_by_a_personal_token(): void
    {
        [$maker, $owner] = $this->signedIn(self::OPENS_PEOPLE);
        $viewId = $this->made($owner, 'Not for a key', []);
        $key = $this->key(self::OPENS_PEOPLE);

        $this->callOperation('GET', '/api/v1/savedViews', null, $key)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'By a key'], $key)->assertStatus(403);
        $this->assertTrue($this->stored(SavedView::class)->where('public_id', $viewId)->where('name', 'Not for a key')->exists());
    }

    public function test_a_shared_view_with_a_filter_the_reader_may_not_use_is_not_listed_to_them_and_its_maker_is_given_it_whole(): void
    {
        [, $owner] = $this->signedIn([...self::OPENS_PEOPLE, Permission::MoneyPaymentMethodView]);
        [, $as] = $this->signedIn(self::READS_PEOPLE);
        $parameters = ['standing' => 'good', 'savedMethod' => 'none'];
        $cut = $this->made($owner, 'Good and without a card', $parameters);
        $whole = $this->made($owner, 'Good', ['standing' => 'good']);

        $given = $this->given($as);
        $this->assertArrayNotHasKey($cut, $given, 'A view that would open wider than its name says is not given.');
        $this->assertSame(['standing' => 'good'], ApiTestCase::withoutTags($given[$whole]['parameters']));
        $this->assertSame($parameters, $this->given($owner)[$cut]['parameters'], 'Its maker is given it whole.');
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['parameters' => $parameters], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.paymentMethod.view');
    }

    public function test_a_page_of_views_is_cut_after_the_views_left_out_so_no_gap_tells_they_are_there(): void
    {
        $sample = new SampleReport('paged'.substr($this->ids->next()->value, 0, 12), ReportPeriodType::Day, false, Permission::MembersPersonListView, static fn (ReportQuery $query): array => [], colourFilters: VisibilityClass::Age);
        $this->app->make(ReportDefinitions::class)->add(static fn (): SampleReport => $sample);
        $key = $sample->key();
        [, $owner] = $this->signedIn([...self::OPENS_PEOPLE, Permission::MembersDateOfBirthView]);
        [, $as] = $this->signedIn(self::READS_PEOPLE);
        $cut = $this->made($owner, 'By colour first', ['colour' => 'red'], reportKey: $key);
        $whole = $this->made($owner, 'Every colour after', [], reportKey: $key);
        $lastCut = $this->made($owner, 'By colour last', ['colour' => 'blue'], reportKey: $key);
        $alsoWhole = $this->made($owner, 'Every colour again', [], reportKey: $key);
        $trailingCut = $this->made($owner, 'By colour after all', ['colour' => 'red'], reportKey: $key);

        $first = $this->callOperation('GET', '/api/v1/savedViews?reportKey='.$key.'&limit=1', null, $as)->assertStatus(200);
        $this->assertSame([$whole], array_column((array) $first->json('items'), 'id'), 'The page of one holds the view after the one left out.');
        $cursor = $first->json('nextCursor');
        $this->assertIsString($cursor);
        $second = $this->callOperation('GET', '/api/v1/savedViews?'.http_build_query(['reportKey' => $key, 'limit' => 1, 'cursor' => $cursor]), null, $as)->assertStatus(200);
        $this->assertSame([$alsoWhole], array_column((array) $second->json('items'), 'id'), 'The next page is full, past the view left out.');
        $this->assertNull($second->json('nextCursor'), 'The last view given ends the list, with no page of nothing after it.');
        $this->assertSame([$whole, $alsoWhole], array_column((array) $this->callOperation('GET', '/api/v1/savedViews?reportKey='.$key.'&limit=2', null, $as)->json('items'), 'id'));
        $this->assertSame([$cut, $whole, $lastCut, $alsoWhole, $trailingCut], array_column((array) $this->callOperation('GET', '/api/v1/savedViews?reportKey='.$key.'&limit=5&mine=true', null, $owner)->json('items'), 'id'));
    }

    public function test_a_shared_view_in_an_order_the_reader_may_not_use_is_not_listed_to_them_and_a_run_in_it_is_refused(): void
    {
        $sample = new SampleReport('sorted'.substr($this->ids->next()->value, 0, 12), ReportPeriodType::Day, false, Permission::MembersPersonListView, static fn (ReportQuery $query): array => []);
        $sorted = new SortedSampleReport($sample, [new ReportSort('age', VisibilityClass::Age), new ReportSort('count')]);
        $this->app->make(ReportDefinitions::class)->add(static fn (): SortedSampleReport => $sorted);
        [, $owner] = $this->signedIn([...self::OPENS_PEOPLE, Permission::MembersDateOfBirthView]);
        [, $as] = $this->signedIn(self::OPENS_PEOPLE);
        $byAge = $this->made($owner, 'By age', [], sort: 'age', reportKey: $sorted->key());
        $byCount = $this->made($owner, 'By count', [], sort: 'count', reportKey: $sorted->key());

        $given = $this->given($as);
        $this->assertArrayNotHasKey($byAge, $given, 'A view in an order the reader may not use is not given.');
        $this->assertSame('count', $given[$byCount]['sort']);
        $this->assertSame('age', $this->given($owner)[$byAge]['sort']);
        $this->callOperation('POST', '/api/v1/reports/'.$sorted->key().'/runs', ['sort' => 'age'], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.dateOfBirth.view');
    }

    public function test_a_shared_view_is_listed_only_to_one_who_could_open_its_list_by_every_permission_the_list_asks(): void
    {
        $invoices = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyInvoiceView, Permission::MoneyAccountView];
        [, $invoicer] = $this->signedIn([...$invoices, Permission::MembersPersonView]);
        [, $noPayers] = $this->signedIn($invoices);
        $open = $this->made($invoicer, 'Open invoices', ['state' => 'open'], reportKey: 'invoiceList');

        $this->callOperation('POST', '/api/v1/reports/invoiceList/runs', [], $noPayers)->assertStatus(202);
        $this->callOperation('GET', '/api/v1/invoices', null, $noPayers)->assertStatus(403)->assertJsonPath('error.permission', 'members.person.view');
        $this->assertArrayNotHasKey($open, $this->given($noPayers), 'The list of invoices asks to see every payer\'s name, so one who may run its report and not open it is not given its views.');
        $this->assertArrayHasKey($open, $this->given($this->signedIn([...$invoices, Permission::MembersPersonView])[1]));
        $this->assertArrayHasKey($open, $this->given($invoicer, mine: true), 'Its maker\'s own listing is as it was.');
    }

    public function test_a_parameter_or_an_order_the_report_no_longer_declares_is_given_to_nobody(): void
    {
        [, $owner] = $this->signedIn(self::READS_PEOPLE);
        $viewId = $this->made($owner, 'Good', ['standing' => 'good'], sort: 'displayName');
        $view = $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail();
        DB::transaction(static fn (): bool => $view->forceFill(['parameters' => ['standing' => 'good', 'retired' => 'yes'], 'sort' => 'retired'])->save());

        foreach ([$owner, $this->signedIn(self::READS_PEOPLE)[1]] as $as) {
            $theirs = $this->given($as)[$viewId];
            $this->assertSame([['standing' => 'good'], null], ApiTestCase::withoutTags([$theirs['parameters'], $theirs['sort']]));
        }
    }

    public function test_a_maker_who_may_no_longer_run_its_report_changes_nothing_of_their_view_and_may_still_remove_it(): void
    {
        [$maker, $owner] = $this->signedIn(self::OPENS_PEOPLE);
        $viewId = $this->made($owner, 'Shared before', ['standing' => 'good']);
        $grant = $this->stored(RoleGrant::class)->where('person_id', $maker->id)->sole();
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->end($grant, ActedBy::system())));
        $before = $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray();

        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'Taken over', 'shared' => false, 'parameters' => []], $owner)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.personList.view');
        $this->assertSame($before, $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray(), 'Nothing of it changed.');
        $this->callOperationFromRead('DELETE', '/api/v1/savedViews/'.$viewId, null, $owner)->assertStatus(204);
        $this->assertFalse($this->stored(SavedView::class)->where('public_id', $viewId)->exists());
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

            $unknown->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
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
     * Save a view of a report, the list of people unless another is named.
     *
     * @param  array<string, string>  $maker  The maker's headers.
     * @param  string  $name  Its name.
     * @param  array<string, string>  $parameters  Its parameters.
     * @param  bool  $shared  Whether it is shared.
     * @param  ?string  $sort  Its order.
     * @param  string  $reportKey  Its report.
     * @return string Its id.
     */
    private function made(array $maker, string $name, array $parameters, bool $shared = true, ?string $sort = null, string $reportKey = 'peopleList'): string
    {
        $body = ['reportKey' => $reportKey, 'name' => $name, 'parameters' => $parameters === [] ? new \stdClass : $parameters, 'shared' => $shared, ...($sort === null ? [] : ['sort' => $sort])];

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
