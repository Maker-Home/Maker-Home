<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\ImportType;
use App\Models\Imports\ImportLink;
use App\Services\Imports\ImportEngine;
use App\Support\Imports\ImportFields;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * How the import engine reads its source and how a run ends when something fails (docs/design.md MIG-2,
 * MIG-3, R86, LOG-3): every page to the end, before anything is placed; one record for each source id
 * however often the source gives it; a refusal on a later page fails the run with nothing placed; a
 * source that throws fails it; and a failure while placing keeps what was written, with its links and
 * its counts, and logs nothing of the person being written.
 */
final class ImportEngineReadingTest extends ImportsTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_a_source_that_gives_a_page_it_gave_before_fails_the_run_as_endless(): void
    {
        $source = $this->source();
        $this->held->endless($source->name());

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Failed, $run->state);
        $this->assertStringContainsString('gave the same page of people twice', (string) $run->failure);
    }

    public function test_a_run_reads_every_page_to_the_end(): void
    {
        $source = $this->source();
        $records = [];
        for ($n = 1; $n <= ImportEngine::PAGE + 50; $n++) {
            $records[] = self::membershipRecord("q{$n}", "nobody{$n}", 'level-1', $this->day(-1), $this->day(29));
        }
        $this->held->hold($source->name(), ...$records);

        $run = $this->importFrom($source, true);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $this->assertSame(ImportEngine::PAGE + 50, $run->unplacedCount, 'Every record of both pages is met.');
        $this->assertContains(['memberships', ImportEngine::PAGE + 50, 0], $this->comparison($run));
    }

    public function test_a_record_the_source_gives_twice_is_placed_and_counted_once(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('t1', 'Tansy Sample'), self::personRecord('t2', 'Teasel Sample'), self::personRecord('t1', 'Tansy Sample'));

        $run = $this->importFrom($source);

        $this->assertSame([2, 0, 0], [$run->madeCount, $run->changedCount, $run->unchangedCount]);
        $this->assertSame(['people', 2, 2], $this->comparison($run)[0]);
    }

    public function test_a_refusal_on_a_later_page_fails_the_run_before_anything_is_placed(): void
    {
        $source = $this->source();
        $records = [];
        for ($n = 1; $n <= ImportEngine::PAGE + 1; $n++) {
            $records[] = self::personRecord("r{$n}", "Rue Sample {$n}");
        }
        $this->held->hold($source->name(), ...$records);
        $this->held->refuseFrom($source->name(), 2, new Refusal(RefusalCode::Unavailable, 'The account is over its limit of requests a minute.', 'Over.'));
        $people = $this->rows('people');

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Failed, $run->state);
        $this->assertSame('The source refused a read: The account is over its limit of requests a minute.', $run->failure);
        $this->assertSame([0, 0], [$run->madeCount, $run->unplacedCount]);
        $this->assertSame($people, $this->rows('people'), 'Nothing of the first page is placed.');
        $this->assertTrue($this->log->has('warning', 'An import run failed: its source refused a read'));
    }

    public function test_a_source_that_throws_fails_the_run(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('b1', 'Bryony Sample'));
        $this->held->breakSource($source->name());

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Failed, $run->state);
        $this->assertNotNull($run->failure);
        $this->assertStringStartsWith('The source refused a read: ', $run->failure, 'The registry\'s guard answers for a plugin that throws.');
        $this->assertSame(0, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->count());
    }

    public function test_a_failure_while_placing_keeps_what_was_written_and_logs_no_detail_of_the_person(): void
    {
        $source = $this->source();
        $tail = $this->tail();
        $this->held->hold(
            $source->name(),
            self::personRecord('w1', "Woad Sample {$tail}"),
            new ImportedRecord(ImportType::People, 'w2', [ImportFields::NAME => "Wren \xff Sample {$tail}"]),
            self::personRecord('w3', "Yarrow Sample {$tail}"),
        );

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Failed, $run->state);
        $this->assertSame('It stopped on an unexpected failure (Illuminate\Database\QueryException).', $run->failure);
        $this->assertSame(1, $run->madeCount, 'What was written before the failure is counted.');
        $this->assertSame(['w1'], $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->pluck('source_reference')->all(), 'It is kept, with its link.');
        $failures = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'An import run failed'));
        $this->assertCount(1, $failures);
        $this->assertSame('error', $failures[0]['level']);
        $this->assertStringContainsString('SQLSTATE[22021]', (string) json_encode($failures[0]['context'], JSON_INVALID_UTF8_SUBSTITUTE));
        $this->assertStringNotContainsString($tail, (string) json_encode($this->log->entries(), JSON_INVALID_UTF8_SUBSTITUTE), 'No log line carries the person being written.');
    }
}
