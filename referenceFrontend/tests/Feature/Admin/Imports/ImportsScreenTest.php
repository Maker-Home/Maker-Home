<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Imports;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Imports\ShowImportRun;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\IncludedPages;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * The imports screens on an import source's own page and under it: runs listed with their filter and what each did for
 * each of three people by what they may see, the plain form starting only a dry run and the real run started from a
 * finished dry run's page behind its confirm, a run read with its counts and comparison, and each form that starts a
 * run carrying the idempotency key its page drew (MIG-3, MIG-6, INT-6).
 */
final class ImportsScreenTest extends IntegrationScreenTestCase
{
    private const string RUN_ID = 'ImportRu';

    private const string SOURCE_ID = 'ImportSo';

    private const string LINKED_ID = 'LinkedPe';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A run's page names its source by readPlugin, which answers it to whoever may see its runs.
        $this->api->always('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::onlyRuns());
    }

    public function test_the_runs_are_on_the_sources_page_after_its_settings_for_a_person_who_may_see_both(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->respond('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::source([], [self::runsSection(true)]));
        $this->api->respond('GET', '/api/v1/plugins/'.self::SOURCE_ID.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/importRuns', 200, ['items' => [self::importRun(), self::importRun(['id' => 'Impo0002', 'dryRun' => false, 'state' => 'failed', 'failure' => 'The source did not answer.', 'madeCount' => 0, 'changedCount' => 0, 'unchangedCount' => 0])], 'previousCursor' => null, 'nextCursor' => 'nextRuns']);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'?runState=finished');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Plugins', true);
        self::assertMenuOffers($response, 'Imports', false);
        $response->assertSeeInOrder(['data-testid="sectionSettings"', 'data-testid="sectionFaults"', 'data-testid="sectionImportRuns"', 'Start a dry run', 'Runs'], false);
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
        $this->api->respond('GET', '/api/v1/importRuns', 200, ['items' => [self::importRun(['type' => 'incremental', 'dryRun' => false, 'changedSince' => self::at('-1 day'), 'comparison' => []]), self::importRun(['id' => 'Impo0002', 'personId' => self::PERSON_ID, 'dryRun' => false])], 'previousCursor' => null, 'nextCursor' => null]);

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
        $this->api->respond('GET', '/api/v1/importRuns', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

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
        $this->api->respond('GET', '/api/v1/plugins/'.self::SOURCE_ID, 404, self::refusal('notFound', 'That was not found.'));

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID);

        $response->assertNotFound()->assertSee('That was not found.');
        self::assertMenuOffers($response, 'Plugins', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/importRuns'));
    }

    public function test_a_run_of_another_source_than_the_address_names_is_not_found(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['pluginId' => 'Im000002']));

        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertNotFound();
    }

    public function test_the_plain_form_starts_only_a_dry_run_whatever_it_sends(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('POST', '/api/v1/importRuns', 202, self::importRun(['state' => 'waiting', 'finishedAt' => null, 'comparison' => []]));

        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs', ['pluginId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.done', 'Dry run started');
        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs', ['pluginId' => self::SOURCE_ID, 'mode' => 'real', 'dryRun' => 'false']);

        $sent = array_map(static fn (array $call): mixed => $call['body'], $this->api->callsTo('POST', '/api/v1/importRuns'));
        $this->assertSame([
            ['pluginId' => self::SOURCE_ID, 'dryRun' => true],
            ['pluginId' => self::SOURCE_ID, 'dryRun' => true],
        ], $sent);
    }

    public function test_a_finished_dry_run_offers_the_real_run_behind_a_confirm_that_names_the_source(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::source());

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk();

        $response->assertSeeInOrder(['data-testid="recordHead"', 'data-testid="realRunForm"', '<summary class="btn btn-outline-primary btn-sm">Start the real run</summary>', 'action="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/real"', 'data-mh-page', 'data-testid="sectionRun"'], false);
        $response->assertDontSee('name="pluginId"', false);
        $response->assertSee('Start the real import from Sample source?')->assertSee('A real run reads Sample source again and saves what it finds here.');
        $response->assertSeeInOrder(['Imported from', 'Sample source']);
        self::assertAnAdminPage($response);
    }

    public function test_the_real_run_is_offered_on_no_other_run_and_to_nobody_who_may_not_run_imports(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['dryRun' => false]));
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->assertDontSee('data-testid="realRunForm"', false);

        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['state' => 'running', 'finishedAt' => null]));
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->assertDontSee('data-testid="realRunForm"', false);

        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['type' => 'incremental', 'changedSince' => self::at('-1 day'), 'comparison' => []]));
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->assertDontSee('data-testid="realRunForm"', false);
    }

    public function test_an_incremental_run_says_the_moment_it_read_changes_since_and_has_no_comparison(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['type' => 'incremental', 'dryRun' => false, 'changedSince' => self::at('-1 day'), 'comparison' => []]));
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk();

        $response->assertSee('<title>An incremental run', false);
        $response->assertSeeInOrder(['Type', 'Incremental', 'Changes since', self::shown('-1 day')]);
        $response->assertDontSee('data-testid="sectionComparison"', false)->assertDontSee('data-testid="realRunForm"', false);
    }

    public function test_the_real_run_is_drawn_disabled_for_a_person_who_may_only_look(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->api->respond('GET', '/api/v1/plugins/'.self::SOURCE_ID, 404, self::refusal('notFound', 'That was not found.'));

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->assertSee('A plugin you may not see')->assertDontSee('>'.self::SOURCE_ID.'<', false)->assertDontSee(' id="realRun"', false);

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="realRunForm">Start the real run/', (string) $response->getContent());
    }

    public function test_the_confirmed_real_run_is_sent_as_one_that_writes_and_a_refusal_goes_back_to_the_run(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('POST', '/api/v1/importRuns', 202, self::importRun(['id' => 'Impo0002', 'dryRun' => false, 'state' => 'waiting', 'finishedAt' => null, 'comparison' => []]));

        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs/real', ['pluginId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/Impo0002')
            ->assertSessionHas('admin.done', 'Run started');
        $this->api->respond('POST', '/api/v1/importRuns', 409, self::refusal('runInProgress', 'A run from this source is still going.'));
        $this->from('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->post('/admin/plugins/'.self::SOURCE_ID.'/runs/real', ['pluginId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'runInProgress', 'message' => 'A run from this source is still going.', 'fields' => [], 'form' => 'startRealImportRun']);

        $this->assertSame(['pluginId' => self::SOURCE_ID, 'dryRun' => false], $this->api->callsTo('POST', '/api/v1/importRuns')[0]['body']);
    }

    public function test_each_form_that_starts_a_run_sends_the_key_its_page_drew_and_keeps_it_after_an_unsure_refusal_and_a_cancelled_dialog(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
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

            $this->api->respond('POST', '/api/v1/importRuns', 503, self::refusal('unavailable', 'The import cannot be started now. Try again shortly.'));
            $this->from(url($page))->post($action, [IdempotencyKeys::FIELD => $key])->assertRedirect(url($page));
            $this->assertSame($key, $this->keyOn($this->get($page)), "{$which}: after an unsure refusal the page keeps the key it sent.");

            $this->api->respond('POST', '/api/v1/importRuns', 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
            $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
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
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::MembersPersonView);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['reason' => 'Two people here hold its address.']),
            self::line([
                'type' => 'invoices', 'sourceReference' => '50117', 'reason' => 'The source changed this invoice after it was brought, so it is left as it was imported.',
                'name' => 'INV-0042', 'at' => '2030-03-04T05:00:00Z', 'recordType' => 'invoice', 'record' => ['id' => 'InvoiceA', 'etag' => '"r00000000000000000000000000000000"', 'name' => 'INV-0042'], 'person' => self::linkedPerson(),
                'differences' => [['field' => 'total', 'source' => '$40.00', 'here' => '$35.00'], ['field' => 'dueOn', 'source' => '2030-03-10T05:00:00Z', 'here' => '2030-03-12T05:00:00Z'], ['field' => 'payer', 'source' => null, 'here' => null]],
                'step' => 'Correct it here if it should follow', 'stepAt' => 'here', 'sourceUrl' => 'https://source.example.org/admin/invoices/details/?documentId=50117',
            ]),
            self::line(['sourceReference' => 'source-4715', 'reason' => 'Their first access card field at the source does not hold a card number, so no card is brought from it.', 'recordType' => 'person', 'person' => self::linkedPerson(), 'differences' => [['field' => 'accessCard', 'source' => '12-AB34', 'here' => null]], 'step' => 'Nothing to do']),
            self::line(['type' => 'events', 'sourceReference' => '6021', 'reason' => 'This event gives no place.', 'name' => 'Open shop night', 'at' => '2030-03-06T23:00:00Z', 'step' => 'Give it a place at Sample source', 'stepAt' => 'source', 'sourceUrl' => 'https://source.example.org/admin/events/6021']),
        ], 'previousCursor' => null, 'nextCursor' => 'nextUnplaced']);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSee('data-testid="dryRun"', false)->assertSee('A dry run changes nothing')->assertSee('<title>A full run', false);
        $response->assertSeeInOrder(['Type', 'Full'])->assertDontSee('Changes since');
        $response->assertSeeInOrder(['Members on the first plan, current', '120', '118', '-2', 'Members on the second plan, lapsed', '7', '7', 'None']);
        $response->assertSeeInOrder(['Record', 'Type', 'Reason', 'What to do', 'Source', 'source-4711', 'Person', 'Two people here hold its address.']);
        $html = (string) $response->getContent();
        $this->assertSame(2, substr_count(self::rowOf($html, 'source-4711'), '—'), 'A line with nothing beside its reason has a dash for its step and its source.');
        $invoice = self::rowOf($html, 'INV-0042');
        $this->assertStringContainsString('<a href="http://localhost/admin/invoices/InvoiceA" data-testid="unplacedRecordLink">INV-0042</a>', $invoice);
        $this->assertStringContainsString('datetime="2030-03-04T05:00:00Z"', $invoice);
        $this->assertStringNotContainsString('50117</code>', $invoice, 'A named record is not drawn by its reference.');
        $this->assertMatchesRegularExpression('#<dt>Total</dt>\s*<dd>Sample source: \$40\.00\. Here: \$35\.00\.</dd>\s*<dt>Due</dt>\s*<dd>Sample source: <time datetime="2030-03-10T05:00:00Z".*?</time>\. Here: <time datetime="2030-03-12T05:00:00Z".*?</time>\.</dd>\s*<dt>Payer</dt>\s*<dd>differs</dd>#s', $invoice);
        $this->assertStringContainsString('<a href="http://localhost/admin/invoices/InvoiceA" data-testid="unplacedStepHere">Correct it here if it should follow</a>', $invoice);
        $this->assertStringContainsString('<a href="https://source.example.org/admin/invoices/details/?documentId=50117" target="_blank" rel="noopener noreferrer" data-testid="unplacedAtSource">Open in Sample source</a>', $invoice);
        $person = self::rowOf($html, 'access card field');
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::LINKED_ID.'">Linked Sample</a>', $person);
        $this->assertStringContainsString('Nothing to do', $person);
        $this->assertMatchesRegularExpression('#<dt>First access card</dt>\s*<dd>Sample source: 12-AB34\. Here: —\.</dd>#', $person, 'A card line shows the value the source gives.');
        $event = self::rowOf($html, 'Open shop night');
        $this->assertStringContainsString('Event', $event);
        $this->assertStringContainsString('<a href="https://source.example.org/admin/events/6021" target="_blank" rel="noopener noreferrer" data-testid="unplacedStepAtSource">Give it a place at Sample source</a>', $event);
        $response->assertSee('data-label="Sample source"', false)->assertSee('data-label="Difference"', false);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'?cursor=nextUnplaced"', false);
        $response->assertSeeInOrder(['People who may be duplicates', '1']);
        $response->assertSeeInOrder(['Records it would add', '3', 'Records it would change', '1', 'Records already up to date', '120', 'Records it would skip', '0']);
        $response->assertDontSee('data-testid="runFailure"', false);
    }

    public function test_each_line_is_offered_only_the_settling_the_api_says_it_takes(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['sourceReference' => 'source-4711', 'reason' => 'Nobody here holds its address.', 'linkable' => true, 'step' => 'Link their record to a person here']),
            self::line(['sourceReference' => 'source-4712', 'reason' => 'Its name differs from the one here.', 'person' => self::linkedPerson()]),
            self::line(['sourceReference' => 'source-4713', 'reason' => 'Nobody here holds its address.', 'person' => self::linkedPerson(), 'settled' => true]),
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
        $response->assertSeeInOrder(['source-4712', 'Its name differs from the one here.', 'source-4713', 'Linked by an admin']);
        $linkable = self::rowOf($html, 'source-4711');
        $this->assertStringContainsString('data-testid="findPersonToLink"', $linkable);
        $this->assertStringNotContainsString('Link their record to a person here', $linkable, 'A line the API says can be linked is offered the link in place of its step.');
    }

    public function test_a_conflict_the_run_left_is_listed_in_its_words_and_offered_nothing(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['type' => 'memberships', 'sourceReference' => 'source-4724', 'reason' => 'The source no longer gives this membership, but it is billed here, so the import leaves it.', 'name' => 'Family', 'recordType' => 'membership', 'record' => ['id' => 'Membersh', 'etag' => '"r00000000000000000000000000000000"', 'name' => 'Family'], 'person' => self::linkedPerson(), 'step' => 'End it here if it should end', 'stepAt' => 'here']),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSeeInOrder(['Family', 'for', 'Linked Sample', 'Membership', 'The source no longer gives this membership, but it is billed here, so the import leaves it.']);
        $response->assertSee('<a href="http://localhost/admin/memberships/Membersh" data-testid="unplacedStepHere">End it here if it should end</a>', false);
        $this->assertDoesNotMatchRegularExpression('/data-testid="(findPersonToLink|unlinkForm)"/', (string) $response->getContent(), 'A conflict is settled where the record is, not from its line.');
    }

    public function test_a_person_who_may_only_look_is_drawn_finding_and_undoing_disabled(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['linkable' => true]),
            self::line(['sourceReference' => 'source-4713', 'person' => self::linkedPerson(), 'settled' => true]),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/<(a|details) [^>]*data-testid="(findPersonToLink|unlinkForm)"/', $html);
        foreach (['findPersonToLink' => 'Find the person', 'unlinkForm' => 'Undo the link'] as $control => $label) {
            $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="'.$control.'">'.$label.'/', $html);
        }
    }

    public function test_the_pages_of_the_imports_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID, [PermissionKey::SystemImportRunView], function (): void {
            $this->api->always('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::onlyRuns());
            $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
            $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
                self::line(['linkable' => true]),
                self::line(['sourceReference' => 'source-4713', 'person' => self::linkedPerson(), 'settled' => true]),
            ], 'previousCursor' => null, 'nextCursor' => null]);
        });
        $this->assertControlsDisabledNotLeftOut('/admin/plugins/'.self::SOURCE_ID, [PermissionKey::SystemImportRunView], function (): void {
            $this->api->always('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::onlyRuns());
            $this->api->respond('GET', '/api/v1/importRuns', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        });
    }

    public function test_the_person_to_link_is_found_by_search_and_leads_to_the_confirm(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::source());
        $this->api->respond('GET', '/api/v1/people', 200, ['items' => [
            ['id' => self::LINKED_ID, 'etag' => '"rfeb9b13ebc05dcdd51c89fc7556ffd2c"', 'displayName' => 'Sample Person', 'email' => 'sample.person@example.org'],
            ['id' => 'OtherPer', 'etag' => '"rc746ac9906d17921b92916b4f9e14b12"', 'displayName' => 'Sample Person'],
        ], 'previousCursor' => null, 'nextCursor' => 'morePeople']);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links?sourceReference=source-4711&search=Sample');

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSeeInOrder(['source-4711', 'Sample source']);
        $response->assertSee('name="sourceReference" value="source-4711"', false)->assertSee('value="Sample"', false);
        $response->assertSeeInOrder(['Sample Person', 'sample.person@example.org', 'Sample Person']);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID.'?sourceReference=source-4711"', false);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/OtherPer?sourceReference=source-4711"', false);
        $response->assertDontSee('data-testid="linkRecordForm"', false);
        $this->assertSame(['search' => 'Sample', 'limit' => '10', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/people')['query']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.self::LINKED_ID.'/importLinks'));
    }

    public function test_a_search_the_api_refuses_is_shown_in_its_words_under_the_box(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/people', 403, self::refusal('permissionMissing', 'You may not list people.'));

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links?sourceReference=source-4711&search=Sample');

        $response->assertForbidden()->assertSee('You may not list people.')->assertSee('data-testid="findPersonForm"', false);
    }

    public function test_the_confirm_names_the_person_before_anything_is_sent(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::source());
        $this->api->respond('GET', '/api/v1/people/'.self::LINKED_ID, 200, ['id' => self::LINKED_ID, 'etag' => '"rfeb9b13ebc05dcdd51c89fc7556ffd2c"', 'displayName' => 'Sample Person', 'email' => 'sample.person@example.org', 'signInAddress' => 'signs.in@example.org']);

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
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/people/'.self::LINKED_ID, 200, ['id' => self::LINKED_ID, 'etag' => '"rfeb9b13ebc05dcdd51c89fc7556ffd2c"', 'displayName' => 'Sample Person']);
        $this->api->respond('GET', '/api/v1/plugins/'.self::SOURCE_ID, 404, self::refusal('notFound', 'That was not found.'));

        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID.'?sourceReference=source-4711')->assertOk()
            ->assertSee('Sample Person')->assertDontSee('data-testid="linkPersonEmail"', false)->assertDontSee('data-testid="linkPersonSignIn"', false)
            ->assertSee('the system you are importing from')->assertDontSee('>'.self::SOURCE_ID.'<', false);

        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->respond('GET', '/api/v1/people/OtherPer', 404, self::refusal('notFound', 'There is no such person.'));
        $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/OtherPer?sourceReference=source-4711')->assertNotFound()
            ->assertSee('There is no such person.')->assertDontSee('data-testid="linkRecordForm"', false);
    }

    public function test_linking_a_record_asks_for_a_reauthentication_for_the_person_and_finishes_with_the_kept_form(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $path = '/api/v1/people/'.self::LINKED_ID.'/importLinks';
        $this->api->respond('POST', $path, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $action = '/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID;
        $input = ['pluginId' => self::SOURCE_ID, 'sourceReference' => 'source-4711'];

        $this->from($action.'?sourceReference=source-4711')->post($action, $input)->assertRedirect();
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['linkImportedRecord', ['personId' => self::LINKED_ID]], [$body['operationId'], $body['pathParameters']]);
        $this->api->respond('POST', $path, 201, ['id' => 'ImportLi', 'etag' => '"r54eb2439f46c9e3c6d54414ce936267e"', 'pluginId' => self::SOURCE_ID, 'sourceReference' => 'source-4711', 'personId' => self::LINKED_ID]);

        $this->sendAgainAfterTheReauthentication('POST', $action)
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.done', 'Record linked');
        $sent = $this->api->callsTo('POST', $path);
        $this->assertCount(2, $sent);
        $this->assertSame(['pluginId' => self::SOURCE_ID, 'sourceReference' => 'source-4711'], $sent[1]['body']);
    }

    public function test_a_link_the_api_refuses_goes_back_to_the_run_in_its_words(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('POST', '/api/v1/people/'.self::LINKED_ID.'/importLinks', 422, self::refusal('unknownReference', 'That record is not one the source left unplaced.'));

        $this->post('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID, ['pluginId' => self::SOURCE_ID, 'sourceReference' => 'source-4711'])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'unknownReference', 'message' => 'That record is not one the source left unplaced.', 'fields' => []]);
    }

    public function test_a_link_is_undone_through_a_reauthentication_for_the_person_and_the_source(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $path = '/api/v1/people/'.self::LINKED_ID.'/importLinks/'.self::SOURCE_ID;
        $this->api->respond('DELETE', $path, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $action = '/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID;

        $this->from('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->delete($action, ['pluginId' => self::SOURCE_ID])->assertRedirect();
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['removeImportLink', ['personId' => self::LINKED_ID, 'pluginId' => self::SOURCE_ID]], [$body['operationId'], $body['pathParameters']]);
        $this->api->respond('DELETE', $path, 200, ['personId' => self::LINKED_ID, 'sourceReferences' => ['source-4713'], 'membershipIds' => [], 'householdId' => null]);

        $this->sendAgainAfterTheReauthentication('DELETE', $action)
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionMissing('admin.done');
        $this->assertCount(2, $this->api->callsTo('DELETE', $path));
    }

    public function test_an_undo_the_api_refuses_goes_back_to_the_run_in_its_words(): void
    {
        $this->holding(PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('DELETE', '/api/v1/people/'.self::LINKED_ID.'/importLinks/'.self::SOURCE_ID, 409, self::refusal('runInProgress', 'A run from this source is still going.'));

        $this->delete('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID.'/links/'.self::LINKED_ID, ['pluginId' => self::SOURCE_ID])
            ->assertRedirect('http://localhost/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'runInProgress', 'message' => 'A run from this source is still going.', 'fields' => []]);
    }

    public function test_an_undo_refused_in_place_is_drawn_in_its_records_row(): void
    {
        $this->holding(PermissionKey::SystemImportRunView, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunCreate);
        $this->api->respond('DELETE', '/api/v1/people/'.self::LINKED_ID.'/importLinks/'.self::SOURCE_ID, 409, self::refusal('runInProgress', 'A run from this source is still going.'));
        $this->api->always('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->always('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [
            self::line(['sourceReference' => 'source-4713', 'person' => self::linkedPerson(), 'settled' => true]),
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
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun(['dryRun' => false, 'state' => 'failed', 'failure' => 'The source answered with a page it could not read.', 'madeCount' => 4, 'changedCount' => 2, 'unchangedCount' => 9, 'refusedCount' => 1, 'comparison' => []]));
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID)->assertOk();

        $response->assertSee('data-testid="runFailure"', false)->assertSeeInOrder(['The run failed', 'The source answered with a page it could not read.']);
        $response->assertSeeInOrder(['Records added', '4', 'Records changed', '2', 'Records already up to date', '9', 'Records skipped', '1']);
        $response->assertDontSee('Records it would add');
    }

    public function test_a_run_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->respond('GET', '/api/v1/importRuns/'.self::RUN_ID, 404, self::refusal('notFound', 'There is no such run.'));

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
        return ['etag' => '"r9df474c6d3ceb28514baa133f5e6ad32"', ...IncludedPages::fold([
            'id' => self::RUN_ID,
            'pluginId' => self::SOURCE_ID,
            'dryRun' => true,
            'personId' => null,
            'state' => 'finished',
            'startedByPersonId' => self::PERSON_ID,
            'startedAt' => self::at('-1 hour'),
            'finishedAt' => self::at('-55 minutes'),
            'comparison' => [
                ['etag' => '"r48ba8c888405e5c15f5b3f225beb63c3"', 'measure' => 'Members on the first plan, current', 'source' => 120, 'here' => 118],
                ['etag' => '"r0bbed831a945559ac07523a1f534092f"', 'measure' => 'Members on the second plan, lapsed', 'source' => 7, 'here' => 7],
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
            ...$overrides,
        ], ['comparison'])];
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
            'name' => null,
            'at' => null,
            'recordType' => null,
            'record' => null,
            'person' => null,
            'differences' => [],
            'step' => null,
            'stepAt' => null,
            'sourceUrl' => null,
            'settled' => false,
            'linkable' => false,
        ], ...$overrides];
    }

    /**
     * The row of the records' table that holds a text.
     *
     * @param  string  $html  The page.
     * @param  string  $text  The text, as the page writes it.
     */
    private static function rowOf(string $html, string $text): string
    {
        preg_match_all('#<tr>.*?</tr>#s', $html, $rows);
        $found = array_values(array_filter($rows[0], static fn (string $row): bool => str_contains($row, $text)));
        self::assertCount(1, $found, "One row holds {$text}.");

        return $found[0];
    }

    /**
     * The person a line names, as a mention of a person is given.
     *
     * @return array<string, mixed>
     */
    private static function linkedPerson(): array
    {
        return ['id' => self::LINKED_ID, 'etag' => '"rfeb9b13ebc05dcdd51c89fc7556ffd2c"', 'name' => 'Linked Sample'];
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
        return PluginAnswers::section('importRuns', ['pluginId' => self::SOURCE_ID, 'mayStartRuns' => $mayAct, 'mayLinkRecords' => $mayAct, 'mayUnlinkRecords' => $mayAct, 'mayRefreshPeople' => false, 'waitingForAPerson' => 2]);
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
            'incomingWebhookUrl' => null,
            'listensTo' => [],
            'recentFaultCount' => 0,
        ], ...$overrides], $more);
    }
}
