<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Permissions\RoleGrant;
use App\Models\Reports\SavedView;
use App\Services\Permissions\RoleGrantService;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Reports\ReportQuery;
use Illuminate\Support\Facades\DB;
use Tests\Support\Reports\SampleReport;

/**
 * A change of a saved view takes only what its maker is given (docs/design.md API-26, REP-3): once its maker
 * may no longer see the field a filter of it is on, that filter is left out of what they are given, keeps its
 * value through a change of the view's filters, and a change of it sent anyway is refused.
 */
final class SavedViewWithheldTest extends ReportsTestCase
{
    public function test_a_filter_its_maker_is_no_longer_given_keeps_its_value_and_one_sent_on_it_is_refused(): void
    {
        $sample = new SampleReport('withheld'.substr($this->ids->next()->value, 0, 12), ReportPeriodType::Day, false, Permission::MembersPersonListView, static fn (ReportQuery $query): array => [], colourFilters: VisibilityClass::Private);
        $this->app->make(ReportDefinitions::class)->add(static fn (): SampleReport => $sample);
        [$maker, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->grantPermissionsTo($maker, [Permission::MembersPersonView]);
        $body = ['reportKey' => $sample->key(), 'name' => 'Red ones', 'parameters' => ['colour' => 'red'], 'shared' => false];
        $path = '/api/v1/savedViews/'.$this->callOperation('POST', '/api/v1/savedViews', $body, [...$as, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
        $grant = $this->stored(RoleGrant::class)->where('person_id', $maker->id)->orderByDesc('id')->firstOrFail();
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->end($grant, ActedBy::system())));
        $as = $this->signedInAgain($maker);

        $this->callOperationFromRead('PATCH', $path, ['parameters' => ['colour' => 'blue']], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['parameters.colour']]]);
        $changed = $this->callOperationFromRead('PATCH', $path, ['name' => 'Renamed', 'parameters' => []], $as)->assertStatus(200);

        $this->assertSame([], (array) $changed->json('parameters'), 'The filter is not given to its maker now.');
        $this->assertSame(['colour' => 'red'], (array) $this->stored(SavedView::class)->where('public_id', basename($path))->sole()->parameters, 'It keeps its value.');
    }
}
