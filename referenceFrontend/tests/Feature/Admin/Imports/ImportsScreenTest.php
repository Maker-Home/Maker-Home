<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Imports;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Imports\ShowImportRun;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * The imports screens, on an import source's own page and under it (docs/design.md MIG-3, MIG-6, R575):
 * runs listed on the source's page with their filter, pages and what each did, for each of three people:
 * one who may see the settings and the runs, one who may see only the runs, and one who may see
 * neither; the plain form starting only a dry run, and the real run started from a finished dry run's
 * page behind its confirm; a run read with its counts, why it failed, its comparison and the records it
 * could not place; each refusal in the API's words; the old addresses gone; and nothing offered to a
 * person without the permission. Each form that starts a run carries the idempotency key its page drew, kept
 * after an unsure refusal and after the dialog that confirms it is the person was cancelled.
 */
final class ImportsScreenTest extends IntegrationScreenTestCase
{
    private const string RUN_ID = 'ImportRunId00000000001';

    private const string SOURCE_ID = 'ImportSourceId00000001';

    private const string LINKED_ID = 'LinkedPersonId00000001';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A run's page names its source by readPlugin, which answers it to whoever may see its runs.
        $this->api->always('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::onlyRuns());
    }

    public function test_the_runs_are_on_the_sources_page_after_its_settings_and_facts_for_a_person_who_may_see_both(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::source([], [
            PluginAnswers::section('facts', ['lines' => [['label' => 'Waiting for a person', 'value' => '2 records', 'at' => null, 'tone' => 'warning']]]),
            self::runsSection(true),
        ]));
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [self::importRun(), self::importRun(['id' => 'ImportRunId00000000002', 'dryRun' => false, 'state' => 'failed', 'failure' => 'The source did not answer.', 'madeCount' => 0, 'changedCount' => 0, 'unchangedCount' => 0])], 'previousCursor' => null, 'nextCursor' => 'nextRuns']);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'?runState=finished');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Plugins', true);
        self::assertMenuOffers($response, 'Imports', false);
        $response->assertSeeInOrder(['data-testid="sectionSettings"', 'data-testid="sectionFaults"', 'data-testid="sectionFacts"', 'Waiting for a person', '2 records', 'data-testid="sectionImportRuns"', 'Start a dry run', 'Runs'], false);
        $response->assertSeeInOrder([self::shown('-1 hour'), 'Full, dry run', 'Finished', self::shown('-55 minutes'), '2']);
        $response->assertSee('action="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs" data-mh-page data-testid="startForm"', false)->assertDontSee('name="pluginId"', false);
        $response->assertSee('<a class="mh-chip" href="http://localhost/admin/plugins/'.self::SOURCE_ID.'?runState=finished" data-mh-target="runChips runTypeChips faultsList runsList"  aria-current="true" >Finished</a>', false);
        $response->assertSeeInOrder(['Would add 3, change 1, leave 120 unchanged and skip 0', 'Failed', 'The source did not answer.', 'Added 0, changed 0, left 0 unchanged, skipped 0']);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'?from=%2Fadmin%2Fplugins%2F'.self::SOURCE_ID.'%3FrunState%3Dfinished"', false);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'?runState=finished&amp;runsCursor=nextRuns"', false);
        $this->assertSame(['pluginId' => self::SOURCE_ID, 'state' => 'finished', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/importRuns')['query']);
    }

    public function test_the_runs_are_filtered_by_type_and_each_says_its_type(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [self::importRun(['type' => 'incremental', 'dryRun' => false, 'changedSince' => self::at('-1 day'), 'comparison' => []]), self::importRun(['id' => 'ImportRunId00000000002', 'personId' => self::PERSON_ID, 'dryRun' => false])], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'?type=incremental');

        $response->assertOk();
        $response->assertSeeInOrder(['data-testid="run"', 'Incremental', 'data-testid="run"', 'Full, one person'], false);
        $response->assertSee('<a class="mh-chip" href="http://localhost/admin/plugins/'.self::SOURCE_ID.'?type=incremental" data-mh-target="runChips runTypeChips faultsList runsList"  aria-current="true" >Incremental</a>', false);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'" data-mh-target="runChips runTypeChips faultsList runsList" >All types</a>', false);
        $this->assertSame(['pluginId' => self::SOURCE_ID, 'type' => 'incremental', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/importRuns')['query']);
    }

    public function test_a_person_who_may_see_only_the_runs_is_shown_the_runs_no_setting_or_status_and_a_dry_run_drawn_disabled(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID);

        $response->assertOk()->assertSee('No import has run yet.')->assertSee('Import runs')->assertSee('Sample source');
        self::assertMenuOffers($response, 'Plugins', false);
        $response->assertDontSee('Settings and keys')->assertDontSee('Recent problems')->assertDontSee('data-testid="pluginState"', false);
        $response->assertDontSee('data-testid="switchOffForm"', false)->assertDontSee('data-testid="switchOnForm"', false);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="startRun">Start a dry run/', (string) $response->getContent());
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plugins/'.self::SOURCE_ID.'/faults'), 'The faults are not asked of a person shown no settings.');
    }

    public function test_a_person_who_may_see_neither_is_shown_the_apis_refusal_and_not_offered_the_plugins(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID, 404, self::refusal('notFound', 'That was not found.'));

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID);

        $response->assertNotFound()->assertSee('That was not found.');
        self::assertMenuOffers($response, 'Plugins', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/importRuns'));
    }

    public function test_the_old_addresses_of_the_imports_are_gone(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);

        $this->get('/admin/imports')->assertNotFound();
        $this->get('/admin/imports/'.self::RUN_ID)->assertNotFound();
        $this->assertContains($this->post('/admin/imports', ['pluginId' => self::SOURCE_ID])->getStatusCode(), [404, 405], 'Nothing answers a form sent to the old address.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/importRuns'));
    }

    public function test_a_run_of_another_source_than_the_address_names_is_not_found(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['pluginId' => 'ImportSourceId00000002']));

        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertNotFound();
    }

    public function test_the_plain_form_starts_only_a_dry_run_whatever_it_sends(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('POST', '/api/v1/importRuns', 202, self::importRun(['state' => 'waiting', 'finishedAt' => null, 'comparison' => []]));

        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs', ['pluginId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.done', 'A dry run was started. It changes nothing.');
        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs', ['pluginId' => self::SOURCE_ID, 'mode' => 'real', 'dryRun' => 'false']);

        $sent = array_map(static fn (array $call): mixed => $call['body'], $this->api->callsTo('POST', '/api/v1/importRuns'));
        $this->assertSame([
            ['pluginId' => self::SOURCE_ID, 'dryRun' => true],
            ['pluginId' => self::SOURCE_ID, 'dryRun' => true],
        ], $sent);
    }

    public function test_a_finished_dry_run_offers_the_real_run_behind_a_confirm_that_names_the_source(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::source());

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk();

        $response->assertSeeInOrder(['data-testid="recordHead"', 'data-testid="realRunForm"', '<summary class="btn btn-outline-primary btn-sm">Start the real run</summary>', 'action="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/real"', 'data-mh-page', 'data-testid="sectionRun"'], false);
        $response->assertDontSee('name="pluginId"', false);
        $response->assertSee('Start the real import from Sample source?')->assertSee('A real run reads Sample source again and saves what it finds here.');
        $response->assertSeeInOrder(['Imported from', 'Sample source']);
        self::assertAnAdminPage($response);
    }

    public function test_the_real_run_is_offered_on_no_other_run_and_to_nobody_who_may_not_run_imports(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['dryRun' => false]));
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->assertDontSee('data-testid="realRunForm"', false);

        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['state' => 'running', 'finishedAt' => null]));
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->assertDontSee('data-testid="realRunForm"', false);

        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['type' => 'incremental', 'changedSince' => self::at('-1 day'), 'comparison' => []]));
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->assertDontSee('data-testid="realRunForm"', false);
    }

    public function test_an_incremental_run_says_the_moment_it_read_changes_since_and_has_no_comparison(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['type' => 'incremental', 'dryRun' => false, 'changedSince' => self::at('-1 day'), 'comparison' => []]));
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk();

        $response->assertSee('<title>An incremental run', false);
        $response->assertSeeInOrder(['Type', 'Incremental', 'Changes since', self::shown('-1 day')]);
        $response->assertDontSee('data-testid="sectionComparison"', false)->assertDontSee('data-testid="realRunForm"', false);
    }

    public function test_the_real_run_is_drawn_disabled_for_a_person_who_may_only_look(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID, 404, self::refusal('notFound', 'That was not found.'));

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->assertSee('A plugin you may not see')->assertDontSee('>'.self::SOURCE_ID.'<', false)->assertDontSee(' id="realRun"', false);

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="realRunForm">Start the real run/', (string) $response->getContent());
    }

    public function test_the_confirmed_real_run_is_sent_as_one_that_writes_and_a_refusal_goes_back_to_the_run(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('POST', '/api/v1/importRuns', 202, self::importRun(['id' => 'ImportRunId00000000002', 'dryRun' => false, 'state' => 'waiting', 'finishedAt' => null, 'comparison' => []]));

        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs/real', ['pluginId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/ImportRunId00000000002')
            ->assertSessionHas('admin.done', 'A real run was started. It saves what it finds.');
        $this->api->answer('POST', '/api/v1/importRuns', 409, self::refusal('runInProgress', 'A run from this source is still going.'));
        $this->from('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->post('/admin/plugins/'.self::SOURCE_ID.'/runs/real', ['pluginId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'runInProgress', 'message' => 'A run from this source is still going.', 'fields' => [], 'form' => 'startRealImportRun']);

        $this->assertSame(['pluginId' => self::SOURCE_ID, 'dryRun' => false], $this->api->callsTo('POST', '/api/v1/importRuns')[0]['body']);
    }

    public function test_each_form_that_starts_a_run_sends_the_key_its_page_drew_and_keeps_it_after_an_unsure_refusal_and_a_cancelled_dialog(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->always('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::source([], [self::runsSection(true)]));
        $this->api->always('GET', '/api/v1/plugins/'.self::SOURCE_ID.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/importRuns', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->always('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/importRuns/'.self::RUN_ID.'/neighbors', 200, ['etag' => '"rf3bc321ade091197facebffa883f5a44"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
        $source = '/admin/plugins/'.self::SOURCE_ID;
        // Opened from the source's page, as its list of runs leads to it.
        $run = $source.'/runs/'.self::RUN_ID.'?from='.urlencode($source);
        $forms = ['the dry run' => [$source, $source.'/runs'], 'the real run' => [$run, $source.'/runs/real']];

        foreach ($forms as $which => [$page, $action]) {
            $key = $this->keyOn($this->get($page)->assertOk());
            $this->assertNotSame($key, $this->keyOn($this->get($page)), "{$which}: each view of the page draws a key of its own.");

            $this->api->answer('POST', '/api/v1/importRuns', 503, self::refusal('unavailable', 'The import cannot be started now. Try again shortly.'));
            $this->from(url($page))->post($action, [IdempotencyKeys::FIELD => $key])->assertRedirect(url($page));
            $this->assertSame($key, $this->keyOn($this->get($page)), "{$which}: after an unsure refusal the page keeps the key it sent.");

            $this->api->answer('POST', '/api/v1/importRuns', 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
            $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
            $this->from(url($page))->post($action, [IdempotencyKeys::FIELD => $key])->assertRedirect(url($page));
            $state = session(Reauthentications::DIALOG_KEY.'.state');
            $this->assertIsString($state, "{$which}: the dialog was drawn.");
            $this->get('/confirm/cancel?state='.urlencode($state))->assertRedirect(url($page));
            $this->assertSame($key, $this->keyOn($this->get($page)), "{$which}: cancelled, the page keeps the key it sent, so the next press repeats that sending.");
        }

        $sent = array_map(static fn (array $call): mixed => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/importRuns'));
        $this->assertCount(4, $sent);
        $this->assertSame([$sent[0], $sent[0]], [$sent[1], $sent[1]], 'The dry run sent its key each time.');
        $this->assertSame([$sent[2], $sent[2]], [$sent[3], $sent[3]], 'The real run sent its key each time.');
        $this->assertNotSame($sent[0], $sent[2], 'The two forms carry keys of their own.');
    }

    /**
     * The idempotency key the one form that starts a run carries on a page.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    private function keyOn(TestResponse $response): string
    {
        $this->assertSame(1, preg_match_all('/name="'.IdempotencyKeys::FIELD.'" value="([0-9a-f]{32})"/', (string) $response->getContent(), $found), 'The page carries one key.');

        return $found[1][0];
    }

    public function test_a_run_shows_its_comparison_and_the_records_it_could_not_place(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['reason' => 'Two people here hold its address.']),
        ], 'previousCursor' => null, 'nextCursor' => 'nextUnplaced']);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSee('data-testid="dryRun"', false)->assertSee('A dry run changes nothing')->assertSee('<title>A full run', false);
        $response->assertSeeInOrder(['Type', 'Full'])->assertDontSee('Changes since');
        $response->assertSeeInOrder(['Members on the first plan, current', '120', '118', '-2', 'Members on the second plan, lapsed', '7', '7', 'None']);
        $response->assertSeeInOrder(['source-4711', 'Person', 'Two people here hold its address.']);
        $response->assertSee('data-label="Sample source"', false)->assertSee('data-label="Difference"', false);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'?cursor=nextUnplaced"', false);
        $response->assertSeeInOrder(['People who may be duplicates', '1']);
        $response->assertSeeInOrder(['Records it would add', '3', 'Records it would change', '1', 'Records already up to date', '120', 'Records it would skip', '0']);
        $response->assertDontSee('data-testid="runFailure"', false);
    }

    public function test_each_line_is_offered_only_the_settling_the_api_says_it_takes(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['sourceReference' => 'source-4711', 'reason' => 'Nobody here holds its address.', 'linkable' => true]),
            self::line(['sourceReference' => 'source-4712', 'reason' => 'Its name differs from the one here.', 'personId' => self::LINKED_ID]),
            self::line(['sourceReference' => 'source-4713', 'reason' => 'Nobody here holds its address.', 'personId' => self::LINKED_ID, 'settled' => true]),
            self::line(['type' => 'memberships', 'sourceReference' => 'source-4714', 'reason' => 'The source no longer gives it.', 'personId' => self::LINKED_ID, 'gone' => true]),
            self::line(['type' => 'people', 'sourceReference' => 'source-4715', 'reason' => 'The source no longer gives it.', 'personId' => self::LINKED_ID, 'gone' => true, 'settled' => true]),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $html = (string) $response->getContent();
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links?sourceReference=source-4711"', false);
        $this->assertSame(1, substr_count($html, 'data-testid="findPersonToLink"'), 'Only the line the API says can be linked leads to the link.');
        $response->assertDontSee('name="personId"', false)->assertDontSee('value="'.self::LINKED_ID.'"', false);
        $this->assertSame(1, substr_count($html, 'data-testid="unlinkForm"'), 'Only the record linked by hand offers the undo.');
        $response->assertSee('action="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID.'"', false)->assertSee('name="_method" value="DELETE"', false);
        $response->assertSee('Their details stay as they are now, and later imports no longer update them.', false);
        $this->assertSame(1, substr_count($html, 'data-testid="settleForm"'), 'Only the record gone and not settled offers the settling.');
        $response->assertSee('action="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/settlements"', false);
        $response->assertSee('name="type" value="memberships"', false)->assertSee('name="sourceReference" value="source-4714"', false)->assertSee('name="endsOn"', false);
        $response->assertSeeInOrder(['source-4712', 'Its name differs from the one here.', 'Not resolved']);
        $response->assertSeeInOrder(['source-4713', 'Linked by an admin', 'source-4714', 'Mark as resolved', 'source-4715', 'Resolved']);
    }

    public function test_a_record_no_longer_given_whose_link_ended_another_way_says_how_and_is_not_offered_the_settling(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['sourceReference' => 'source-4722', 'reason' => 'The source no longer gives it.', 'personId' => self::LINKED_ID, 'gone' => true, 'settled' => true, 'linkEnd' => 'settled']),
            self::line(['sourceReference' => 'source-4723', 'reason' => 'The source no longer gives it.', 'personId' => self::LINKED_ID, 'gone' => true, 'linkEnd' => 'undone']),
            self::line(['type' => 'memberships', 'sourceReference' => 'source-4724', 'reason' => 'The source no longer gives it.', 'personId' => self::LINKED_ID, 'gone' => true, 'linkEnd' => 'leftHousehold']),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSeeInOrder(['source-4722', 'Resolved', 'source-4723', 'An admin undid its link', 'source-4724', 'Its link ended when the person left the household']);
        $response->assertDontSee('data-testid="settleForm"', false);
    }

    public function test_a_person_who_may_only_look_is_drawn_finding_undoing_and_resolving_disabled(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['linkable' => true]),
            self::line(['sourceReference' => 'source-4713', 'personId' => self::LINKED_ID, 'settled' => true]),
            self::line(['sourceReference' => 'source-4714', 'personId' => self::LINKED_ID, 'gone' => true]),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/<(a|details) [^>]*data-testid="(findPersonToLink|unlinkForm|settleForm)"/', $html);
        foreach (['findPersonToLink' => 'Find the person', 'unlinkForm' => 'Undo the link', 'settleForm' => 'Mark as resolved'] as $control => $label) {
            $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="'.$control.'">'.$label.'/', $html);
        }
    }

    public function test_the_pages_of_the_imports_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID, [PermissionKey::SystemImportRunView], function (): void {
            $this->api->always('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::onlyRuns());
            $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
            $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
                self::line(['linkable' => true]),
                self::line(['sourceReference' => 'source-4713', 'personId' => self::LINKED_ID, 'settled' => true]),
                self::line(['sourceReference' => 'source-4714', 'personId' => self::LINKED_ID, 'gone' => true]),
            ], 'previousCursor' => null, 'nextCursor' => null]);
        });
        $this->assertControlsDisabledNotLeftOut('/admin/plugins/'.self::SOURCE_ID, [PermissionKey::SystemImportRunView], function (): void {
            $this->api->always('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::onlyRuns());
            $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        });
    }

    public function test_the_person_to_link_is_found_by_search_and_leads_to_the_confirm(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::source());
        $this->api->answer('GET', '/api/v1/people', 200, ['items' => [
            ['id' => self::LINKED_ID, 'etag' => '"rfeb9b13ebc05dcdd51c89fc7556ffd2c"', 'displayName' => 'Sample Person', 'email' => 'sample.person@example.org'],
            ['id' => 'OtherPersonId000000001', 'etag' => '"rc746ac9906d17921b92916b4f9e14b12"', 'displayName' => 'Sample Person'],
        ], 'previousCursor' => null, 'nextCursor' => 'morePeople']);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links?sourceReference=source-4711&search=Sample');

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSeeInOrder(['source-4711', 'Sample source']);
        $response->assertSee('name="sourceReference" value="source-4711"', false)->assertSee('value="Sample"', false);
        $response->assertSeeInOrder(['Sample Person', 'sample.person@example.org', 'Sample Person']);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID.'?sourceReference=source-4711"', false);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/OtherPersonId000000001?sourceReference=source-4711"', false);
        $response->assertDontSee('data-testid="linkRecordForm"', false);
        $this->assertSame(['search' => 'Sample', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/people')['query']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.self::LINKED_ID.'/importLinks'));
    }

    public function test_a_search_the_api_refuses_is_shown_in_its_words_under_the_box(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/people', 403, self::refusal('permissionMissing', 'You may not list people.'));

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links?sourceReference=source-4711&search=Sample');

        $response->assertForbidden()->assertSee('You may not list people.')->assertSee('data-testid="findPersonForm"', false);
    }

    public function test_the_confirm_names_the_person_before_anything_is_sent(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::source());
        $this->api->answer('GET', '/api/v1/people/'.self::LINKED_ID, 200, ['id' => self::LINKED_ID, 'etag' => '"rfeb9b13ebc05dcdd51c89fc7556ffd2c"', 'displayName' => 'Sample Person', 'email' => 'sample.person@example.org', 'signInAddress' => 'signs.in@example.org']);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID.'?sourceReference=source-4711');

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSee('Link the record to Sample Person?');
        $response->assertSeeInOrder(['Person', 'Sample Person', 'Email address', 'sample.person@example.org', 'Sign-in email', 'signs.in@example.org', 'Imported from', 'Sample source', 'Reference', 'source-4711']);
        $response->assertSee('later imports update Sample Person\'s details from this record', false);
        $response->assertSee('action="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID.'"', false);
        $response->assertSee('name="pluginId" value="'.self::SOURCE_ID.'"', false)->assertSee('name="sourceReference" value="source-4711"', false);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.self::LINKED_ID.'/importLinks'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
    }

    public function test_the_confirm_names_only_what_the_api_gives_and_a_person_it_does_not_give_is_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/people/'.self::LINKED_ID, 200, ['id' => self::LINKED_ID, 'etag' => '"rfeb9b13ebc05dcdd51c89fc7556ffd2c"', 'displayName' => 'Sample Person']);
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID, 404, self::refusal('notFound', 'That was not found.'));

        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID.'?sourceReference=source-4711')->assertOk()
            ->assertSee('Sample Person')->assertDontSee('data-testid="linkPersonEmail"', false)->assertDontSee('data-testid="linkPersonSignIn"', false)
            ->assertSee('the system you are importing from')->assertDontSee('>'.self::SOURCE_ID.'<', false);

        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/people/OtherPersonId000000001', 404, self::refusal('notFound', 'There is no such person.'));
        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/OtherPersonId000000001?sourceReference=source-4711')->assertNotFound()
            ->assertSee('There is no such person.')->assertDontSee('data-testid="linkRecordForm"', false);
    }

    public function test_linking_a_record_asks_for_a_reauthentication_for_the_person_and_finishes_with_the_kept_form(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $path = '/api/v1/people/'.self::LINKED_ID.'/importLinks';
        $this->api->answer('POST', $path, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $action = '/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID;
        $input = ['pluginId' => self::SOURCE_ID, 'sourceReference' => 'source-4711'];

        $this->from($action.'?sourceReference=source-4711')->post($action, $input)->assertRedirect();
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['linkImportedRecord', ['personId' => self::LINKED_ID]], [$body['operationId'], $body['pathParameters']]);
        $this->api->answer('POST', $path, 201, ['id' => 'ImportLinkId0000000001', 'etag' => '"r54eb2439f46c9e3c6d54414ce936267e"', 'pluginId' => self::SOURCE_ID, 'sourceReference' => 'source-4711', 'personId' => self::LINKED_ID]);

        $this->sendAgainAfterTheReauthentication('POST', $action)
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.done', 'The record is linked to the person. The next import updates their details from it.');
        $sent = $this->api->callsTo('POST', $path);
        $this->assertCount(2, $sent);
        $this->assertSame(['pluginId' => self::SOURCE_ID, 'sourceReference' => 'source-4711'], $sent[1]['body']);
    }

    public function test_a_link_the_api_refuses_goes_back_to_the_run_in_its_words(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('POST', '/api/v1/people/'.self::LINKED_ID.'/importLinks', 422, self::refusal('unknownReference', 'That record is not one the source left unplaced.'));

        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID, ['pluginId' => self::SOURCE_ID, 'sourceReference' => 'source-4711'])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'unknownReference', 'message' => 'That record is not one the source left unplaced.', 'fields' => []]);
    }

    public function test_a_link_is_undone_through_a_reauthentication_for_the_person_and_the_source(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $path = '/api/v1/people/'.self::LINKED_ID.'/importLinks/'.self::SOURCE_ID;
        $this->api->answer('DELETE', $path, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $action = '/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID;

        $this->from('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->delete($action, ['pluginId' => self::SOURCE_ID])->assertRedirect();
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['unlinkImportedRecord', ['personId' => self::LINKED_ID, 'pluginId' => self::SOURCE_ID]], [$body['operationId'], $body['pathParameters']]);
        $this->api->answer('DELETE', $path, 200, ['personId' => self::LINKED_ID, 'sourceReferences' => ['source-4713'], 'membershipIds' => [], 'householdId' => null]);

        $this->sendAgainAfterTheReauthentication('DELETE', $action)
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.done', 'The link was undone. The person\'s details stay as they are, and later imports no longer update them.');
        $this->assertCount(2, $this->api->callsTo('DELETE', $path));
    }

    public function test_an_undo_the_api_refuses_goes_back_to_the_run_in_its_words(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('DELETE', '/api/v1/people/'.self::LINKED_ID.'/importLinks/'.self::SOURCE_ID, 409, self::refusal('runInProgress', 'A run from this source is still going.'));

        $this->delete('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID, ['pluginId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'runInProgress', 'message' => 'A run from this source is still going.', 'fields' => []]);
    }

    public function test_a_gone_membership_is_settled_with_its_last_day_through_a_reauthentication(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('POST', '/api/v1/importRuns/settleGoneRecord', 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $action = '/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/settlements';
        $day = substr(self::at('-3 days'), 0, 10);

        $this->from('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->post($action, ['pluginId' => self::SOURCE_ID, 'type' => 'memberships', 'sourceReference' => 'source-4714', 'endsOn' => $day])
            ->assertRedirect();
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['settleGoneImportRecord', []], [$body['operationId'], $body['pathParameters']]);
        $this->api->answer('POST', '/api/v1/importRuns/settleGoneRecord', 204);

        $this->sendAgainAfterTheReauthentication('POST', $action)
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.done', 'The record is marked as resolved. It is off the list and out of the counts.');
        $sent = $this->api->callsTo('POST', '/api/v1/importRuns/settleGoneRecord');
        $this->assertCount(2, $sent);
        $this->assertSame(['pluginId' => self::SOURCE_ID, 'type' => 'memberships', 'sourceReference' => 'source-4714', 'endsOn' => $day], $sent[1]['body']);
    }

    public function test_a_gone_record_is_settled_without_a_day_where_none_is_given_or_it_is_not_a_membership(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('POST', '/api/v1/importRuns/settleGoneRecord', 204);
        $this->api->answer('POST', '/api/v1/importRuns/settleGoneRecord', 204);

        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/settlements', ['pluginId' => self::SOURCE_ID, 'type' => 'memberships', 'sourceReference' => 'source-4714', 'endsOn' => '']);
        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/settlements', ['pluginId' => self::SOURCE_ID, 'type' => 'people', 'sourceReference' => 'source-4715', 'endsOn' => substr(self::at('-3 days'), 0, 10)]);

        $sent = array_map(static fn (array $call): mixed => $call['body'], $this->api->callsTo('POST', '/api/v1/importRuns/settleGoneRecord'));
        $this->assertSame([
            ['pluginId' => self::SOURCE_ID, 'type' => 'memberships', 'sourceReference' => 'source-4714'],
            ['pluginId' => self::SOURCE_ID, 'type' => 'people', 'sourceReference' => 'source-4715'],
        ], $sent);
    }

    public function test_a_settling_the_api_refuses_comes_back_to_its_row_in_its_words_with_the_day_typed(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('POST', '/api/v1/importRuns/settleGoneRecord', 422, self::refusal('inChargeElsewhere', 'Another system bills this membership.', ['endsOn' => 'Give no day for this membership.']));
        $day = substr(self::at('-3 days'), 0, 10);

        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/settlements', ['pluginId' => self::SOURCE_ID, 'type' => 'memberships', 'sourceReference' => 'source-4714', 'endsOn' => $day])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['type' => 'memberships', 'sourceReference' => 'source-4714', 'personId' => self::LINKED_ID, 'gone' => true]),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $page = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk();

        $page->assertSee('Another system bills this membership.')->assertSee('Give no day for this membership.');
        $page->assertSee('is-invalid', false)->assertSee('value="'.$day.'"', false);
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="settle-[0-9a-f]{16}"[^>]*data-testid="settleForm"[^>]*\sopen[\s=>]#', (string) $page->getContent(), 'The refused row\'s box is drawn open, so its words are seen with script off.');
        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/settlements', ['pluginId' => self::SOURCE_ID, 'type' => 'contact', 'sourceReference' => 'source-4714'])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/importRuns/settleGoneRecord'), 'A line of no type the API names is not sent.');
    }

    public function test_marking_a_record_resolved_in_place_redraws_the_records_page_it_was_on_and_the_counts(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('POST', '/api/v1/importRuns/settleGoneRecord', 204);
        $this->api->always('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['unplacedCount' => 1, 'settledCount' => 1]));
        $this->api->always('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['type' => 'people', 'sourceReference' => 'source-4715', 'personId' => self::LINKED_ID, 'gone' => true, 'settled' => true]),
        ], 'previousCursor' => null, 'nextCursor' => null]);
        $page = 'http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'?cursor=pageTwo';

        $this->call('POST', '/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/settlements', ['pluginId' => self::SOURCE_ID, 'type' => 'people', 'sourceReference' => 'source-4715', 'cursor' => 'pageTwo'], [], [], InPlace::pressed(ShowImportRun::RECORDS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowImportRun::RECORDS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowImportRun::RECORDS);
        $this->assertStringContainsString('data-testid="unplacedSettled">Resolved</span>', $parts[ShowImportRun::LIST]);
        $this->assertStringContainsString('<dt>Records not matched</dt>', $parts[ShowImportRun::FACTS]);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The record is marked as resolved.', $html);
        $this->assertSame('pageTwo', $this->api->callsTo('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords')[0]['query']['cursor'] ?? null);
    }

    public function test_an_undo_refused_in_place_is_drawn_in_its_records_row(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportRunSettleGoneRecord);
        $this->api->answer('DELETE', '/api/v1/people/'.self::LINKED_ID.'/importLinks/'.self::SOURCE_ID, 409, self::refusal('runInProgress', 'A run from this source is still going.'));
        $this->api->always('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->always('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['sourceReference' => 'source-4713', 'personId' => self::LINKED_ID, 'settled' => true]),
            self::line(['sourceReference' => 'source-4711']),
        ], 'previousCursor' => null, 'nextCursor' => null]);
        $page = 'http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID;

        $this->call('DELETE', '/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID, ['pluginId' => self::SOURCE_ID, 'sourceReference' => 'source-4713'], [], [], InPlace::pressed(ShowImportRun::RECORDS, $page))
            ->assertRedirect($page);
        $html = (string) $this->get($page)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<code>source-4713</code>.*?data-testid="recordRefused">.*?A run from this source is still going\.#s', InPlace::part($html, ShowImportRun::LIST));
        $this->assertSame(1, substr_count($html, 'A run from this source is still going.'), 'Said once, in its row.');
    }

    public function test_a_failed_run_says_why_and_a_real_one_says_what_it_did(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['dryRun' => false, 'state' => 'failed', 'failure' => 'The source answered with a page it could not read.', 'madeCount' => 4, 'changedCount' => 2, 'unchangedCount' => 9, 'refusedCount' => 1, 'comparison' => []]));
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk();

        $response->assertSee('data-testid="runFailure"', false)->assertSeeInOrder(['The run failed', 'The source answered with a page it could not read.']);
        $response->assertSeeInOrder(['Records added', '4', 'Records changed', '2', 'Records already up to date', '9', 'Records skipped', '1']);
        $response->assertDontSee('Records it would add');
    }

    public function test_a_run_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 404, self::refusal('notFound', 'There is no such run.'));

        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertNotFound()->assertSee('There is no such run.');
    }

    /**
     * A run as `readImportRun` answers it.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function importRun(array $overrides = []): array
    {
        return ['etag' => '"r9df474c6d3ceb28514baa133f5e6ad32"', ...[
            'id' => self::RUN_ID,
            'pluginId' => self::SOURCE_ID,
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
            'settledCount' => 0,
            'type' => 'full',
            'changedSince' => null,
        ], ...$overrides];
    }

    /**
     * A line of what a run could not place, as `listUnplacedRecords` answers it: by default a person's
     * record the run could match to nobody, not linkable, as a line of a run that is not the newest is.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function line(array $overrides = []): array
    {
        return ['etag' => '"rc4d8cac4e7fc308c07cf8339b265d18c"', ...[
            'type' => 'people',
            'sourceReference' => 'source-4711',
            'reason' => 'Nobody here holds its address.',
            'personId' => null,
            'settled' => false,
            'linkable' => false,
            'gone' => false,
            'linkEnd' => null,
        ], ...$overrides];
    }

    /**
     * The import source as readPlugin answers it to a person who may see its runs and not its settings.
     *
     * @return array<string, mixed>
     */
    private static function onlyRuns(): array
    {
        return PluginAnswers::without(self::SOURCE_ID, 'Sample source', 'importSourceInterface', [self::runsSection(false)]);
    }

    /**
     * The source's section of its runs.
     *
     * @param  bool  $mayAct  Whether the person may start runs and place records.
     * @return array<string, mixed>
     */
    private static function runsSection(bool $mayAct): array
    {
        return PluginAnswers::section('importRuns', ['pluginId' => self::SOURCE_ID, 'mayStartRuns' => $mayAct, 'mayLinkRecords' => $mayAct, 'mayUnlinkRecords' => $mayAct, 'maySettleGoneRecords' => $mayAct, 'mayRefreshPeople' => false, 'waitingForAPerson' => 2]);
    }

    /**
     * An import source as `readPlugin` answers it to a person who may see its settings.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @param  list<array<string, mixed>>  $more  The sections after its settings.
     * @return array<string, mixed>
     */
    private static function source(array $overrides = [], array $more = []): array
    {
        return PluginAnswers::withSettings([...[
            'id' => self::SOURCE_ID,
            'etag' => '"ra39cf77f02def018fbbacfd3fe8cee66"',
            'name' => 'Sample source',
            'capability' => 'importSourceInterface',
            'interfaceVersion' => '1.0',
            'accessRuleVersion' => null,
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => null,
            'incomingWebhookAddress' => null,
            'listensTo' => [],
            'recentFaultCount' => 0,
        ], ...$overrides], $more);
    }
}
