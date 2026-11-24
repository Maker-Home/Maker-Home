<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Models\Reports\SavedView;
use App\Services\Audit\MigrationWindow;
use App\Services\Reports\ReportOrderColumns;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Saved views (docs/design.md REP-3): a person's own named sets of a report's parameters, group and
 * order, shared unless their maker says not, through the whole API layer. Who sees and who changes
 * another's view is {@see SavedViewOfAnotherTest}.
 */
final class SavedViewsTest extends ReportsTestCase
{
    public function test_a_view_is_saved_shared_listed_changed_and_removed_by_its_person_alone(): void
    {
        [, $owner] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        [, $other] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $body = ['reportKey' => 'peopleList', 'name' => 'Good standing', 'parameters' => ['standing' => 'good']];

        $made = $this->callOperation('POST', '/api/v1/savedViews', $body, [...$owner, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $this->assertAnswersAsDeclared($made);
        $viewId = (string) $made->json('id');
        $this->assertSame([['standing' => 'good'], null, true], ApiTestCase::withoutTags([$made->json('parameters'), $made->json('sort'), $made->json('shared')]), 'A view is shared to start with.');

        $listed = $this->callOperation('GET', '/api/v1/savedViews?mine=true', null, $owner)->assertStatus(200);
        $this->assertAnswersAsDeclared($listed);
        $this->assertSame([$viewId], array_column((array) $listed->json('items'), 'id'));
        $this->assertSame([], $this->callOperation('GET', '/api/v1/savedViews?mine=true', null, $other)->assertStatus(200)->json('items'));
        $this->assertSame(['mayChange' => false], ApiTestCase::withoutTags($this->yoursGiven($other)[$viewId] ?? null), 'Shared, it is listed to another who may open its list, who may not change it.');

        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'Taken over'], $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', '/api/v1/savedViews/'.$viewId, null, $other)->assertStatus(403);
        $changed = $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['groupBy' => 'standing', 'parameters' => []], $owner)->assertStatus(200);
        $this->assertAnswersAsDeclared($changed);
        $this->assertSame(['Good standing', 'standing', []], [$changed->json('name'), $changed->json('groupBy'), $changed->json('parameters')]);

        $this->callOperationFromRead('DELETE', '/api/v1/savedViews/'.$viewId, null, $owner)->assertStatus(204);
        $this->assertFalse($this->stored(SavedView::class)->where('public_id', $viewId)->exists());
    }

    public function test_a_view_is_refused_without_a_key_for_a_report_it_cannot_run_and_for_what_its_report_does_not_take(): void
    {
        [$person, $owner] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $key = fn (): array => [...$owner, 'Idempotency-Key' => $this->ids->next()->value];

        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'No key'], $owner)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Odd', 'parameters' => ['colour' => 'red']], $key())->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['parameters']]]);
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Odd', 'unknownField' => 1], $key())->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'noSuchReport', 'name' => 'Odd'], $key())->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Twice'], $key())->assertStatus(201);
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Twice'], $key())->assertStatus(409)->assertJsonPath('error.code', 'savedViewNameTaken');
        $this->assertSame(1, $this->stored(SavedView::class)->where('person_id', $person->id)->where('name', 'Twice')->count());
    }

    public function test_a_saved_view_is_for_a_person_only_so_no_key_holds_it_and_one_who_holds_everything_changes_only_their_own(): void
    {
        [, $owner] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $viewId = (string) $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Not for a key', 'shared' => false], [...$owner, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsSavedViewOwn]);
        [, $everything] = $this->signedIn(Permission::cases());

        $this->assertArrayNotHasKey($viewId, $this->yoursGiven($everything), 'Holding every permission reaches no other person\'s view that is not shared.');
        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'Taken over'], $everything)->assertStatus(404);
        $this->callOperationFromRead('DELETE', '/api/v1/savedViews/'.$viewId, null, $everything)->assertStatus(404);
        $this->assertTrue($this->stored(SavedView::class)->where('public_id', $viewId)->where('name', 'Not for a key')->exists());
    }

    public function test_a_view_keeps_an_order_of_its_list_and_refuses_any_other(): void
    {
        [, $owner] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MoneyInvoiceView]);
        $key = fn (): array => [...$owner, 'Idempotency-Key' => $this->ids->next()->value];

        $made = $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Newest first', 'sort' => '-createdAt'], $key())->assertStatus(201);
        $this->assertSame('-createdAt', $made->json('sort'));
        $viewId = (string) $made->json('id');
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Odd order', 'sort' => 'colour'], $key())->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['sort']]]);
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'invoiceList', 'name' => 'No order', 'sort' => 'name'], $key())->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);

        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['sort' => 'displayName'], $owner)->assertStatus(200)->assertJsonPath('sort', 'displayName');
        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'By name'], $owner)->assertStatus(200)->assertJsonPath('sort', 'displayName');
        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['sort' => null], $owner)->assertStatus(200)->assertJsonPath('sort', null);
        $this->assertNull($this->stored(SavedView::class)->where('public_id', $viewId)->value('sort'));
    }

    public function test_while_the_order_and_sharing_columns_are_pending_views_are_kept_and_reports_run_as_before(): void
    {
        [, $owner] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        [, $other] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE saved_views DROP COLUMN sort, DROP COLUMN shared');
                DB::statement('ALTER TABLE report_runs DROP COLUMN sort');
                DB::statement('ALTER TABLE report_schedules DROP COLUMN sort');
            });
            $this->app->instance(ReportOrderColumns::class, new ReportOrderColumns($this->app->make(ConnectionResolverInterface::class)));

            $viewId = (string) $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Pending', 'sort' => '-displayName'], [...$owner, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->assertJsonPath('shared', false)->json('id');
            $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'Still pending', 'shared' => true], $owner)->assertStatus(200);
            $this->assertSame([$viewId], array_column((array) $this->callOperation('GET', '/api/v1/savedViews', null, $owner)->assertStatus(200)->json('items'), 'id'));
            $this->assertSame([], $this->callOperation('GET', '/api/v1/savedViews', null, $other)->assertStatus(200)->json('items'), 'A view is its maker\'s alone until it can be shared.');
            $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['sort' => '-displayName'], $owner)->assertStatus(202)->assertJsonPath('state', 'done');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * What each view a caller is given is to them, every page, by the view's id.
     *
     * @param  array<string, string>  $as  Their headers.
     * @return array<string, mixed>
     */
    private function yoursGiven(array $as): array
    {
        $yours = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/savedViews?'.http_build_query(array_filter(['cursor' => $cursor, 'limit' => 100])), null, $as)->assertStatus(200);
            $yours = [...$yours, ...array_column((array) $page->json('items'), 'yours', 'id')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $yours;
    }
}
