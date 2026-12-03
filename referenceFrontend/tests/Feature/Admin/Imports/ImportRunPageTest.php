<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Imports;

use App\ApiClient\PermissionKey;
use App\Support\Admin\Lists\ListAddress;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * An import run's page (docs/design.md ADM-1, MIG-3): under the record head with no Save, stepping through its
 * plugin's runs as the plugin's page filtered them, Back to that page as it was opened, and the real run as
 * the head's one act.
 */
final class ImportRunPageTest extends IntegrationScreenTestCase
{
    private const string SOURCE_ID = 'ImportSourceId0000000T';

    private const string RUN_ID = 'ImportRunId0000000000T';

    private const string RUN_PAGE = '/admin/plugins/'.self::SOURCE_ID.'/runs/'.self::RUN_ID;

    /** Every permission of the runs' screens. */
    private const array RUNS = [PermissionKey::SystemImportRunView, PermissionKey::SystemImportRunCreate, PermissionKey::SystemImportLinkCreate, PermissionKey::SystemImportLinkDelete, PermissionKey::SystemImportRunSettleGoneRecord];

    public function test_the_plugins_runs_lead_to_each_run_with_their_address_and_the_run_steps_through_them_as_filtered(): void
    {
        $this->holding(...self::RUNS);
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::onlyRuns());
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID.'/neighbors', 200, ['etag' => '"rf3bc321ade091197facebffa883f5a44"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
        $this->api->answer('GET', '/api/v1/importRuns', 200, ['items' => [self::importRun()], 'previousCursor' => null, 'nextCursor' => null]);
        $this->scriptRun();
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => 'ImportRunId000000Newer', 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => self::at('-10 minutes')],
            'next' => ['id' => 'ImportRunId000000Older', 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Not started yet'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $pluginPage = '/admin/plugins/'.self::SOURCE_ID.'?runState=finished&'.ListAddress::FIELD.'='.rawurlencode('/admin/plugins');
        $runsAddress = '/admin/plugins/'.self::SOURCE_ID.'?runState=finished&'.ListAddress::FIELD.'='.rawurlencode('/admin/plugins');
        $kept = ListAddress::FIELD.'='.rawurlencode($runsAddress);

        $plugin = (string) $this->get($pluginPage)->assertOk()->getContent();
        $response = $this->get(self::RUN_PAGE.'?'.$kept)->assertOk();
        $html = (string) $response->getContent();

        self::assertAnAdminPage($response);
        $this->assertStringContainsString('href="'.url(self::RUN_PAGE).'?'.e($kept).'"', $plugin, 'A run\'s row leads to its page with the address of the runs as filtered, the plugin page\'s own way back kept in it.');
        $this->assertSame(['pluginId' => self::SOURCE_ID, 'state' => 'finished'], $this->onlyCallTo('GET', '/api/v1/importRuns/'.self::RUN_ID.'/neighbors')['query'], 'The neighbors are asked within the plugin, under the status filter.');
        $head = InPlace::part($html, 'runHead');
        $this->assertStringContainsString('href="'.url('/admin/plugins/'.self::SOURCE_ID.'/runs/ImportRunId000000Newer').'?'.e($kept).'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/plugins/'.self::SOURCE_ID.'/runs/ImportRunId000000Older').'?'.e($kept).'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A run has no field of its own, so no Save.');
        $this->assertStringNotContainsString('data-testid="more"', $head, 'A run has no other act.');
        $this->assertStringContainsString('data-testid="realRunForm"', $head, 'The real run is the head\'s one act.');
        $this->assertStringContainsString('A dry run changes nothing', $head);
        $this->assertSame(1, substr_count($html, 'data-testid="runState"'), 'Where it stands is said once, in the head.');
        $this->assertSeeInOrderOf($head, ['data-testid="sectionLinks"', '#runFacts', '#runComparison', '#unplacedList']);
        $this->assertSeeInOrderOf($html, ['data-testid="sectionRun"', 'data-testid="sectionComparison"', 'data-testid="sectionRecords"']);
        $this->assertStringNotContainsString('mh-page-header', $html);
    }

    public function test_opened_from_its_plugin_alone_back_leads_to_the_plugin_and_an_address_off_the_admin_screens_is_not_followed(): void
    {
        $this->holding(...self::RUNS);
        $this->scriptRun();
        $this->scriptRun();

        $plain = InPlace::part((string) $this->get(self::RUN_PAGE)->assertOk()->getContent(), 'runHead');
        $elsewhere = InPlace::part((string) $this->get(self::RUN_PAGE.'?'.ListAddress::FIELD.'='.rawurlencode('https://elsewhere.example/admin/plugins'))->assertOk()->getContent(), 'runHead');

        foreach ([$plain, $elsewhere] as $head) {
            $this->assertStringContainsString('href="'.url('/admin/plugins/'.self::SOURCE_ID).'"', $head, 'Back leads to the run\'s plugin.');
            $this->assertStringContainsString('Back to Sample source', $head);
            $this->assertStringNotContainsString('href="https://elsewhere.example', $head);
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/importRuns/'.self::RUN_ID.'/neighbors'));
    }

    /**
     * Script the run's page as it reads the run, its records and its plugin's name.
     */
    private function scriptRun(): void
    {
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID, 200, self::importRun());
        $this->api->answer('GET', '/api/v1/importRuns/'.self::RUN_ID.'/unplacedRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->answer('GET', '/api/v1/plugins/'.self::SOURCE_ID, 200, self::onlyRuns());
    }

    /**
     * Assert that a piece of markup holds each of these, in this order.
     *
     * @param  string  $html  The markup.
     * @param  list<string>  $parts  What it holds, in order.
     */
    private function assertSeeInOrderOf(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'In order: '.$part);
            $at = $found + strlen($part);
        }
    }

    /**
     * The import source as readPlugin answers it to a person who may see its runs and not its settings.
     *
     * @return array<string, mixed>
     */
    private static function onlyRuns(): array
    {
        return PluginAnswers::without(self::SOURCE_ID, 'Sample source', 'importSourceInterface', [
            PluginAnswers::section('importRuns', ['pluginId' => self::SOURCE_ID, 'mayStartRuns' => true, 'mayLinkRecords' => true, 'mayUnlinkRecords' => true, 'maySettleGoneRecords' => true, 'mayRefreshPeople' => false, 'waitingForAPerson' => 0]),
        ]);
    }

    /**
     * A finished dry run of every record, as `readImportRun` answers it.
     *
     * @return array<string, mixed>
     */
    private static function importRun(): array
    {
        return [
            'etag' => '"r9df474c6d3ceb28514baa133f5e6ad32"',
            'id' => self::RUN_ID,
            'pluginId' => self::SOURCE_ID,
            'dryRun' => true,
            'personId' => null,
            'state' => 'finished',
            'startedByPersonId' => null,
            'startedAt' => self::at('-1 hour'),
            'finishedAt' => self::at('-55 minutes'),
            'comparison' => [],
            'unplacedCount' => 0,
            'possibleDuplicateCount' => 0,
            'failure' => null,
            'madeCount' => 3,
            'changedCount' => 1,
            'unchangedCount' => 120,
            'refusedCount' => 0,
            'settledCount' => 0,
            'type' => 'full',
            'changedSince' => null,
        ];
    }
}
