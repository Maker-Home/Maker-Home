<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Tests\Feature\People\PeopleOperationsTestCase;

/**
 * Every answer says where its time went (`docs/reference/architecture.md`): a `Server-Timing` header with the
 * boot, the work, the database's time and statement count, and the peak memory, and nothing else.
 */
final class ServerTimingTest extends PeopleOperationsTestCase
{
    public function test_an_answer_carries_the_four_metrics_and_counts_the_statements_it_ran(): void
    {
        $as = $this->signedIn($this->admin());
        $statements = 0;
        Event::listen(QueryExecuted::class, static function () use (&$statements): void {
            $statements++;
        });

        $timing = $this->callOperation('GET', '/api/v1/people?limit=5', headers: $as)->assertStatus(200)->headers->get('Server-Timing');

        $this->assertIsString($timing);
        $this->assertMatchesRegularExpression('/^boot;dur=\d+\.\d, app;dur=\d+\.\d, db;dur=\d+\.\d;desc="\d+ statements", mem;desc="\d+ MB"$/', $timing);
        $this->assertGreaterThan(0, $statements);
        $this->assertStringContainsString('desc="'.$statements.' statements"', $timing);
    }
}
