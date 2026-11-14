<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Imports;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\IntegrationScreenTestCase;

/**
 * The imports screens (docs/design.md MIG-3, MIG-6, MIG-29): runs listed with their filters and pages,
 * a run started as a dry run unless a real one is chosen, a run read with its comparison and the
 * records it could not place, one person brought up to date; each refusal in the API's words; and
 * nothing offered to a person without the permission.
 */
final class ImportsScreenTest extends IntegrationScreenTestCase
{
    private const string RUN_ID = 'ImportRunId00000000001';

    private const string SOURCE_ID = 'ImportSourceId00000001';

    public function test_the_runs_are_listed_with_the_forms_the_person_may_use(): void
    {
        $this->holding(PermissionKey::SystemImportView, PermissionKey::SystemImportRun, PermissionKey::MembersPersonRefresh, PermissionKey::SystemProviderView);
        $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [self::importRun()], 'nextCursor' => 'nextRuns']);
        $this->api->answer('GET', '/api/v1/providers', 200, ['items' => [self::source()], 'nextCursor' => null]);

        $response = $this->get('/admin/imports?providerId='.self::SOURCE_ID.'&state=finished');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Imports', true);
        $response->assertSeeInOrder([self::shown('-1 hour'), 'Dry run', 'Finished', self::shown('-55 minutes'), '2']);
        $response->assertSee('<option value="'.self::SOURCE_ID.'" >Sample source (in use)</option>', false);
        $response->assertSee('name="mode" value="dryRun" checked', false);
        $response->assertSee('data-testid="refreshForm"', false);
        $response->assertSee('href="http://localhost/admin/imports?providerId='.self::SOURCE_ID.'&amp;state=finished&amp;cursor=nextRuns"', false);
        $this->assertSame(['providerId' => self::SOURCE_ID, 'state' => 'finished'], $this->onlyCallTo('GET', '/api/v1/importRuns')['query']);
        $this->assertSame(['capability' => 'importSource', 'limit' => '200'], $this->onlyCallTo('GET', '/api/v1/providers')['query']);
    }

    public function test_a_person_who_may_only_look_is_offered_no_form_and_the_sources_are_not_asked(): void
    {
        $this->holding(PermissionKey::SystemImportView);
        $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [], 'nextCursor' => null]);

        $response = $this->get('/admin/imports');

        $response->assertOk()->assertSee('No run fits.');
        $response->assertDontSee('data-testid="startForm"', false)->assertDontSee('data-testid="refreshForm"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/providers'));
    }

    public function test_a_person_without_the_permission_is_not_offered_the_screen(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/importRuns', 403, self::refusal('permissionMissing', 'You may not see the import runs.'));

        $response = $this->get('/admin/imports');

        $response->assertForbidden()->assertSee('You may not see the import runs.');
        self::assertMenuOffers($response, 'Imports', false);
    }

    public function test_a_run_is_a_dry_run_unless_a_real_one_is_chosen(): void
    {
        $this->holding(PermissionKey::SystemImportRun);
        $this->api->answer('POST', '/api/v1/importRuns', 202, self::importRun(['state' => 'waiting', 'finishedAt' => null, 'comparison' => []]));

        $this->post('/admin/imports', ['providerId' => self::SOURCE_ID, 'mode' => 'dryRun'])
            ->assertRedirect('http://localhost/admin/imports/'.self::RUN_ID)
            ->assertSessionHas('admin.notice', 'A dry run was started. It writes nothing.');
        $this->api->answer('POST', '/api/v1/importRuns', 202, self::importRun(['dryRun' => true]));
        $this->post('/admin/imports', ['providerId' => self::SOURCE_ID]);
        $this->api->answer('POST', '/api/v1/importRuns', 202, self::importRun(['dryRun' => false]));
        $this->post('/admin/imports', ['providerId' => self::SOURCE_ID, 'mode' => 'real'])
            ->assertSessionHas('admin.notice', 'An import run was started.');

        $sent = array_map(static fn (array $call): mixed => $call['body'], $this->api->callsTo('POST', '/api/v1/importRuns'));
        $this->assertSame([
            ['providerId' => self::SOURCE_ID, 'dryRun' => true],
            ['providerId' => self::SOURCE_ID],
            ['providerId' => self::SOURCE_ID, 'dryRun' => false],
        ], $sent);
    }

    public function test_a_run_the_api_refuses_is_shown_with_its_field_marked(): void
    {
        $this->holding(PermissionKey::SystemImportView, PermissionKey::SystemImportRun);
        $this->api->answer('POST', '/api/v1/importRuns', 409, self::refusal('runInProgress', 'A run from this source is still going.', ['providerId' => 'Wait for its run to finish.']));

        $this->post('/admin/imports', ['providerId' => self::SOURCE_ID, 'mode' => 'dryRun'])->assertRedirect('http://localhost/admin/imports');
        $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [], 'nextCursor' => null]);

        $page = $this->get('/admin/imports');

        $page->assertSee('A run from this source is still going.')->assertSee('Wait for its run to finish.');
        $page->assertSee('class="form-control is-invalid" id="startSource" name="providerId" value="'.self::SOURCE_ID.'"', false);
    }

    public function test_a_run_shows_its_comparison_and_the_records_it_could_not_place(): void
    {
        $this->holding(PermissionKey::SystemImportView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            ['kind' => 'contact', 'sourceReference' => 'source-4711', 'reason' => 'Two people here hold its address.'],
        ], 'nextCursor' => 'nextUnplaced']);

        $response = $this->get('/admin/imports/'.self::RUN_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSee('data-testid="dryRun"', false)->assertSee('Writes nothing');
        $response->assertSeeInOrder(['Members on the first plan, current', '120', '118', '-2', 'Members on the second plan, lapsed', '7', '7', 'None']);
        $response->assertSeeInOrder(['contact', 'source-4711', 'Two people here hold its address.']);
        $response->assertSee('href="http://localhost/admin/imports/'.self::RUN_ID.'?cursor=nextUnplaced"', false);
        $response->assertSeeInOrder(['People who look like someone on record', '1']);
    }

    public function test_a_run_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemImportView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 404, self::refusal('notFound', 'There is no such run.'));

        $this->get('/admin/imports/'.self::RUN_ID)->assertNotFound()->assertSee('There is no such run.');
    }

    public function test_one_person_is_brought_up_to_date_and_a_refusal_is_shown_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonRefresh);
        $this->api->answer('POST', '/api/v1/people/PersonToRefresh0000001/importRefreshes', 202, self::importRun(['personId' => 'PersonToRefresh0000001', 'dryRun' => false]));

        $this->post('/admin/imports/refreshes', ['personId' => 'PersonToRefresh0000001'])
            ->assertRedirect('http://localhost/admin/imports/'.self::RUN_ID)
            ->assertSessionHas('admin.notice', 'The person is being brought up to date from the import source.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/people/PersonToRefresh0000001/importRefreshes'));

        $this->api->answer('POST', '/api/v1/people/SomeoneElse00000000001/importRefreshes', 404, self::refusal('notFound', 'There is no such person.'));
        $this->post('/admin/imports/refreshes', ['personId' => 'SomeoneElse00000000001'])
            ->assertRedirect('http://localhost/admin/imports')
            ->assertSessionHas('admin.refusal', ['code' => 'notFound', 'message' => 'There is no such person.', 'fields' => []])
            ->assertSessionHas('_old_input', ['personId' => 'SomeoneElse00000000001']);
    }

    /**
     * A run as `readImportRun` answers it.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function importRun(array $overrides = []): array
    {
        return [...[
            'id' => self::RUN_ID,
            'providerId' => self::SOURCE_ID,
            'dryRun' => true,
            'personId' => null,
            'state' => 'finished',
            'startedByPersonId' => self::PERSON_ID,
            'startedAt' => self::at('-1 hour'),
            'finishedAt' => self::at('-55 minutes'),
            'comparison' => [
                ['measure' => 'Members on the first plan, current', 'source' => 120, 'here' => 118],
                ['measure' => 'Members on the second plan, lapsed', 'source' => 7, 'here' => 7],
            ],
            'unplacedCount' => 2,
            'possibleDuplicateCount' => 1,
            'failure' => null,
            'madeCount' => 3,
            'changedCount' => 1,
            'unchangedCount' => 120,
            'refusedCount' => 0,
        ], ...$overrides];
    }

    /**
     * An import source as `listProviders` answers it.
     *
     * @return array<string, mixed>
     */
    private static function source(): array
    {
        return [
            'id' => self::SOURCE_ID,
            'name' => 'Sample source',
            'capability' => 'importSource',
            'interfaceVersion' => '1.0',
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => null,
            'incomingWebhookAddress' => null,
            'listensTo' => [],
            'recentFaultCount' => 0,
        ];
    }
}
