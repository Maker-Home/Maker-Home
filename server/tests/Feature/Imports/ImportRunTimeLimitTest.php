<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportRunState;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportRuns;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSettings;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * A run and its time limit (docs/design.md MIG-3, R86): a run that comes near its limit stops between
 * pages, before the queue would stop its worker, and records itself failed with a sentence that says it
 * ran out of time, the type it was reading and how many of each it had read; nothing is placed, so a dry
 * run leaves nothing behind and a real run changes nothing. A run its worker did not finish does not
 * hold up the next start, reads as stopped on the source's page, and is failed with a plain reason.
 */
final class ImportRunTimeLimitTest extends ImportsTestCase
{
    /** How long each page takes: two thirds of one call's limit, so two pages fit in a run of a minute and a third does not. */
    private const int PAGE_SECONDS = IntegrationSettings::DEFAULT_CALL_SECONDS * 2 / 3;

    /** The tables a run places into. */
    private const array PLACED = ['people', 'import_links', 'memberships'];

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->settings->set(ImportSettings::RUN_SECONDS, ImportSettings::LEAST_RUN_SECONDS);
    }

    public function test_a_dry_run_that_reaches_its_time_ends_as_failed_with_its_sentence_and_leaves_nothing(): void
    {
        $source = $this->source();
        $this->holdPeople($source->name(), 2 * ImportEngine::PAGE + 50);
        // Each page takes two thirds of one call's limit, so a third page would not end inside the run's limit, with one call's room kept.
        $this->held->slowReads($source->name(), self::PAGE_SECONDS);
        $before = $this->placed();

        $run = $this->importFrom($source, true);

        $this->assertSame(ImportRunState::Failed, $run->state);
        $this->assertSame('The run timed out while reading people: it stopped before its time limit of 1 minute, and nothing was changed. Read so far: 200 people. Increase the run time limit in the import settings, or retry when the source responds faster.', $run->failure);
        $this->assertCount(2, $this->held->requestsOf($source->name()), 'It stopped before the third page.');
        $this->assertSame($before, $this->placed(), 'A dry run leaves nothing behind.');
        $this->assertSame([0, 0, 0, 0, 0], [$run->madeCount, $run->changedCount, $run->unchangedCount, $run->unplacedCount, $run->refusedCount]);
        $this->assertTrue($this->log->has('warning', 'An import run timed out'));
        $this->assertTrue($this->log->has('info', 'Import run ended'));
    }

    public function test_a_queued_run_that_reaches_its_time_ends_as_failed_and_places_nothing(): void
    {
        $source = $this->source();
        $this->holdPeople($source->name(), 2 * ImportEngine::PAGE + 50);
        $this->held->slowReads($source->name(), self::PAGE_SECONDS);
        $before = $this->placed();
        $queued = $this->runs()->start($source, false, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $queued);

        $run = $this->app->make(ImportEngine::class)->run($queued->publicId->value);

        $this->assertNotNull($run);
        $this->assertSame(ImportRunState::Failed, $run->state);
        $this->assertNotNull($run->finishedAt, 'It records when it ended.');
        $this->assertSame('The run timed out while reading people: it stopped before its time limit of 1 minute, and nothing was changed. Read so far: 200 people. Increase the run time limit in the import settings, or retry when the source responds faster.', $run->failure);
        $this->assertSame($before, $this->placed(), 'What was read is not placed.');
        $this->assertSame(ImportRunState::Failed, $this->reread($queued)->state);
    }

    public function test_a_run_with_room_for_every_page_is_not_stopped(): void
    {
        $source = $this->source();
        $this->holdPeople($source->name(), 2 * ImportEngine::PAGE + 50);
        $this->held->slowReads($source->name(), 2);

        $run = $this->importFrom($source, true);

        $this->assertSame(ImportRunState::Finished, $run->state, (string) $run->failure);
    }

    public function test_a_run_its_worker_did_not_finish_does_not_hold_up_the_next_start_and_reads_as_failed(): void
    {
        $source = $this->source();
        $stuck = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $stuck);
        $this->assertNotNull($this->runs()->markRunning($stuck), 'Its worker took it, and was then stopped: no job and no lock is left.');
        [, $as] = $this->signedIn([Permission::SystemPluginPageView, Permission::SystemImportView]);

        $lines = (array) $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200)->json('sections.0.facts.lines');

        $this->assertSame(['Failed', 'fault'], [$lines[0]['value'], $lines[0]['tone']], 'Its page shows the last run failed.');
        $this->assertSame(['Now', 'No run is waiting or running'], [$lines[1]['label'], $lines[1]['value']]);
        $this->assertSame(ImportRunState::Running, $this->reread($stuck)->state, 'Reading the page writes nothing.');

        $next = $this->runs()->start($source, true, null, null);

        $this->assertInstanceOf(ImportRunRecord::class, $next, $next instanceof Refusal ? $next->message : '');
        $failed = $this->reread($stuck);
        $this->assertSame(ImportRunState::Failed, $failed->state);
        $this->assertSame(ImportRuns::STOPPED, $failed->failure);
        $this->assertNotNull($failed->finishedAt);
    }

    public function test_a_run_a_live_worker_holds_still_reads_as_running_on_its_page(): void
    {
        $source = $this->source();
        $working = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $working);
        $this->assertNotNull($this->runs()->markRunning($working));
        [, $as] = $this->signedIn([Permission::SystemPluginPageView, Permission::SystemImportView]);
        $worker = $this->otherConnection();
        $worker->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([ImportRuns::RUN_LOCK.$source->recordId]);

        try {
            $lines = (array) $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200)->json('sections.0.facts.lines');
            $next = $this->runs()->start($source, true, null, null);
        } finally {
            $worker->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([ImportRuns::RUN_LOCK.$source->recordId]);
        }

        $this->assertSame(['Last run', 'None yet'], [$lines[0]['label'], $lines[0]['value']]);
        $this->assertSame(['Now', 'A run is waiting or running'], [$lines[1]['label'], $lines[1]['value']]);
        $this->assertInstanceOf(Refusal::class, $next);
        $this->assertSame(RefusalCode::RunInProgress, $next->code);
    }

    /**
     * Hold some people for a source.
     *
     * @param  string  $plugin  The source's name.
     * @param  int  $count  How many.
     */
    private function holdPeople(string $plugin, int $count): void
    {
        $records = [];
        for ($n = 1; $n <= $count; $n++) {
            $records[] = self::personRecord("slow{$n}", "Slow Sample {$n}");
        }
        $this->held->hold($plugin, ...$records);
    }

    /**
     * How many rows each table a run places into holds.
     *
     * @return list<int>
     */
    private function placed(): array
    {
        return array_map($this->rows(...), self::PLACED);
    }
}
