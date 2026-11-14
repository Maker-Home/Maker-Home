<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Imports;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\IntegrationScreenTestCase;

/**
 * The imports screens (docs/design.md MIG-3, MIG-6): runs listed with their filters, pages and what each
 * did; the plain form starting only a dry run, and the real run started from a finished dry run's page
 * behind its confirm; a run read with its counts, why it failed, its comparison and the records it could
 * not place; each refusal in the API's words; and nothing offered to a person without the permission.
 */
final class ImportsScreenTest extends IntegrationScreenTestCase
{
    private const string RUN_ID = 'ImportRunId00000000001';

    private const string SOURCE_ID = 'ImportSourceId00000001';

    public function test_the_runs_are_listed_with_the_forms_the_person_may_use(): void
    {
        $this->holding(PermissionKey::SystemImportView, PermissionKey::SystemImportRun, PermissionKey::MembersPersonRefresh, PermissionKey::SystemProviderView);
        $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [self::importRun(), self::importRun(['id' => 'ImportRunId00000000002', 'dryRun' => false, 'state' => 'failed', 'failure' => 'The source did not answer.', 'madeCount' => 0, 'changedCount' => 0, 'unchangedCount' => 0])], 'nextCursor' => 'nextRuns']);
        $this->api->answer('GET', '/api/v1/providers', 200, ['items' => [self::source()], 'nextCursor' => null]);

        $response = $this->get('/admin/imports?providerId='.self::SOURCE_ID.'&state=finished');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Imports', true);
        $response->assertSeeInOrder([self::shown('-1 hour'), 'Dry run', 'Finished', self::shown('-55 minutes'), '2']);
        $response->assertSee('<option value="'.self::SOURCE_ID.'" >Sample source (in use)</option>', false);
        $response->assertSeeInOrder(['Would make 3, change 1, leave 120 as they are, and be refused 0', 'Failed', 'The source did not answer.', 'Made 0, changed 0, left 0 as they were, refused 0']);
        $response->assertSee('Start a dry run')->assertDontSee('name="mode"', false)->assertDontSee('type="radio"', false);
        $response->assertDontSee('data-testid="refreshForm"', false)->assertDontSee('name="personId"', false);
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

    public function test_the_plain_form_starts_only_a_dry_run_whatever_it_sends(): void
    {
        $this->holding(PermissionKey::SystemImportRun);
        $this->api->answer('POST', '/api/v1/importRuns', 202, self::importRun(['state' => 'waiting', 'finishedAt' => null, 'comparison' => []]));

        $this->post('/admin/imports', ['providerId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/imports/'.self::RUN_ID)
            ->assertSessionHas('admin.notice', 'A dry run was started. It writes nothing.');
        $this->post('/admin/imports', ['providerId' => self::SOURCE_ID, 'mode' => 'real', 'dryRun' => 'false']);

        $sent = array_map(static fn (array $call): mixed => $call['body'], $this->api->callsTo('POST', '/api/v1/importRuns'));
        $this->assertSame([
            ['providerId' => self::SOURCE_ID, 'dryRun' => true],
            ['providerId' => self::SOURCE_ID, 'dryRun' => true],
        ], $sent);
    }

    public function test_a_finished_dry_run_offers_the_real_run_behind_a_confirm_that_names_the_source(): void
    {
        $this->holding(PermissionKey::SystemImportView, PermissionKey::SystemImportRun, PermissionKey::SystemProviderView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'nextCursor' => null]);
        $this->api->answer('GET', '/api/v1/providers/'.self::SOURCE_ID, 200, self::source());

        $response = $this->get('/admin/imports/'.self::RUN_ID)->assertOk();

        $response->assertSee('data-bs-target="#realRunModal"', false)->assertSee('action="http://localhost/admin/imports/real"', false);
        $response->assertSee('name="providerId" value="'.self::SOURCE_ID.'"', false);
        $response->assertSee('Bring in Sample source for real?')->assertSee('reads Sample source again and writes what it finds here');
        $response->assertSeeInOrder(['Import source', 'Sample source']);
        self::assertAnAdminPage($response);
    }

    public function test_the_real_run_is_offered_on_no_other_run_and_to_nobody_who_may_not_run_imports(): void
    {
        $this->holding(PermissionKey::SystemImportView, PermissionKey::SystemImportRun);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['dryRun' => false]));
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'nextCursor' => null]);
        $this->get('/admin/imports/'.self::RUN_ID)->assertOk()->assertDontSee('realRunModal', false);

        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['state' => 'running', 'finishedAt' => null]));
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'nextCursor' => null]);
        $this->get('/admin/imports/'.self::RUN_ID)->assertOk()->assertDontSee('realRunModal', false);
    }

    public function test_a_dry_run_is_not_offered_as_real_to_a_person_who_may_only_look(): void
    {
        $this->holding(PermissionKey::SystemImportView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'nextCursor' => null]);

        $this->get('/admin/imports/'.self::RUN_ID)->assertOk()->assertDontSee('realRunModal', false)->assertSee('<code>'.self::SOURCE_ID.'</code>', false);
    }

    public function test_the_confirmed_real_run_is_sent_as_one_that_writes_and_a_refusal_goes_back_to_the_run(): void
    {
        $this->holding(PermissionKey::SystemImportRun);
        $this->api->answer('POST', '/api/v1/importRuns', 202, self::importRun(['id' => 'ImportRunId00000000002', 'dryRun' => false, 'state' => 'waiting', 'finishedAt' => null, 'comparison' => []]));

        $this->post('/admin/imports/real', ['providerId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/imports/ImportRunId00000000002')
            ->assertSessionHas('admin.notice', 'An import run was started. It writes what it finds.');
        $this->api->answer('POST', '/api/v1/importRuns', 409, self::refusal('runInProgress', 'A run from this source is still going.'));
        $this->from('/admin/imports/'.self::RUN_ID)->post('/admin/imports/real', ['providerId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/imports/'.self::RUN_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'runInProgress', 'message' => 'A run from this source is still going.', 'fields' => []]);

        $this->assertSame(['providerId' => self::SOURCE_ID, 'dryRun' => false], $this->api->callsTo('POST', '/api/v1/importRuns')[0]['body']);
    }

    public function test_a_run_the_api_refuses_is_shown_with_its_field_marked(): void
    {
        $this->holding(PermissionKey::SystemImportView, PermissionKey::SystemImportRun);
        $this->api->answer('POST', '/api/v1/importRuns', 422, self::refusal('unknownReference', 'There is no import source with that id.', ['providerId' => 'Choose an import source.']));

        $this->post('/admin/imports', ['providerId' => self::SOURCE_ID])->assertRedirect('http://localhost/admin/imports');
        $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [], 'nextCursor' => null]);

        $page = $this->get('/admin/imports');

        $page->assertSee('There is no import source with that id.')->assertSee('Choose an import source.');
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
        $response->assertSeeInOrder(['Records it would make', '3', 'Records it would change', '1', 'Records already as the source has them', '120', 'Records it would be refused writing', '0']);
        $response->assertDontSee('data-testid="runFailure"', false);
    }

    public function test_a_failed_run_says_why_and_a_real_one_says_what_it_did(): void
    {
        $this->holding(PermissionKey::SystemImportView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['dryRun' => false, 'state' => 'failed', 'failure' => 'The source answered with a page it could not read.', 'madeCount' => 4, 'changedCount' => 2, 'unchangedCount' => 9, 'refusedCount' => 1, 'comparison' => []]));
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'nextCursor' => null]);

        $response = $this->get('/admin/imports/'.self::RUN_ID)->assertOk();

        $response->assertSee('data-testid="runFailure"', false)->assertSeeInOrder(['The run failed', 'The source answered with a page it could not read.']);
        $response->assertSeeInOrder(['Records made', '4', 'Records changed', '2', 'Records already as the source has them', '9', 'Records it was refused writing', '1']);
        $response->assertDontSee('Records it would make');
    }

    public function test_a_run_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemImportView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 404, self::refusal('notFound', 'There is no such run.'));

        $this->get('/admin/imports/'.self::RUN_ID)->assertNotFound()->assertSee('There is no such run.');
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
