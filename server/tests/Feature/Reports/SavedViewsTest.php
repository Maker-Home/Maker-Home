<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Models\Reports\SavedView;

/**
 * Saved views (docs/design.md REP-3): a person's own named sets of a report's parameters, through the
 * whole API layer.
 */
final class SavedViewsTest extends ReportsTestCase
{
    public function test_a_view_is_saved_listed_changed_and_removed_by_its_person_alone(): void
    {
        [, $owner] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList]);
        [, $other] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList]);
        $body = ['reportKey' => 'peopleList', 'name' => 'Good standing', 'parameters' => ['standing' => 'good']];

        $made = $this->callOperation('POST', '/api/v1/savedViews', $body, [...$owner, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $this->assertAnswersAsDeclared($made);
        $viewId = (string) $made->json('id');
        $this->assertSame(['standing' => 'good'], $made->json('parameters'));

        $listed = $this->callOperation('GET', '/api/v1/savedViews', null, $owner)->assertStatus(200);
        $this->assertAnswersAsDeclared($listed);
        $this->assertSame([$viewId], array_column((array) $listed->json('items'), 'id'));
        $this->assertSame([], $this->callOperation('GET', '/api/v1/savedViews', null, $other)->assertStatus(200)->json('items'));

        $this->callOperation('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'Taken over'], $other)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('DELETE', '/api/v1/savedViews/'.$viewId, null, $other)->assertStatus(404);
        $changed = $this->callOperation('PATCH', '/api/v1/savedViews/'.$viewId, ['groupBy' => 'standing', 'parameters' => []], $owner)->assertStatus(200);
        $this->assertAnswersAsDeclared($changed);
        $this->assertSame(['Good standing', 'standing', []], [$changed->json('name'), $changed->json('groupBy'), $changed->json('parameters')]);

        $this->callOperation('DELETE', '/api/v1/savedViews/'.$viewId, null, $owner)->assertStatus(204);
        $this->assertFalse($this->stored(SavedView::class)->where('public_id', $viewId)->exists());
    }

    public function test_a_view_is_refused_without_a_key_for_a_report_it_cannot_run_and_for_what_its_report_does_not_take(): void
    {
        [$person, $owner] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList]);
        $key = fn (): array => [...$owner, 'Idempotency-Key' => $this->ids->next()->value];

        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'No key'], $owner)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Odd', 'parameters' => ['colour' => 'red']], $key())->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['parameters']]]);
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Odd', 'unknownField' => 1], $key())->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'noSuchReport', 'name' => 'Odd'], $key())->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Twice'], $key())->assertStatus(201);
        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Twice'], $key())->assertStatus(409)->assertJsonPath('error.code', 'savedViewNameTaken');
        $this->assertSame(1, $this->stored(SavedView::class)->where('person_id', $person->id)->where('name', 'Twice')->count());
    }

    public function test_a_saved_view_is_for_a_person_only_so_no_key_holds_it_and_one_who_holds_everything_reaches_only_their_own(): void
    {
        [, $owner] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList]);
        $viewId = (string) $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Not for a key'], [...$owner, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::ReportsSavedViewOwn]);
        [, $everything] = $this->signedIn(Permission::cases());

        $this->assertTrue(Permission::ReportsSavedViewOwn->personOnly());
        $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::ReportsSavedViewOwn->value],
        ], $admin)->assertStatus(422)->assertJsonPath('error.code', 'personOnlyPermission');

        $this->assertSame([], $this->callOperation('GET', '/api/v1/savedViews', null, $everything)->assertStatus(200)->json('items'), 'Holding every permission reaches no other person\'s views.');
        $this->callOperation('PATCH', '/api/v1/savedViews/'.$viewId, ['name' => 'Taken over'], $everything)->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/savedViews/'.$viewId, null, $everything)->assertStatus(404);
        $this->assertTrue($this->stored(SavedView::class)->where('public_id', $viewId)->where('name', 'Not for a key')->exists());
    }
}
