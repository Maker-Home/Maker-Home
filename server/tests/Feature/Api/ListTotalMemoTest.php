<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Support\Api\RequestMemo;
use Database\Fixtures\MembershipFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Feature\People\PeopleOperationsTestCase;

/**
 * What a list's total costs a page (docs/design.md API-5): the count's own statements and no more. The
 * count's time limit is held in a transaction of its own that is rolled back, and that rollback leaves
 * what the request has read, since the count writes nothing; any other rollback still empties it.
 */
final class ListTotalMemoTest extends PeopleOperationsTestCase
{
    public function test_a_page_asked_for_its_total_runs_only_the_counts_own_statements_more(): void
    {
        $as = $this->signedIn($this->admin());
        $memberships = $this->app->make(MembershipFixture::class);
        $this->asSomeone(static function () use ($memberships): void {
            $memberships->inGoodStanding();
            $memberships->inGoodStanding();
        });
        // A list by standing reads the standing of its candidates before it counts, and of its rows after.
        $path = '/api/v1/people?limit=5&standing=good';
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200);

        $without = $this->statementsOf(fn (): mixed => $this->callOperation('GET', $path, headers: $as)->assertStatus(200));
        $with = $this->statementsOf(fn (): mixed => $this->callOperation('GET', $path.'&returnTotalSize=true', headers: $as)->assertStatus(200)->assertJsonStructure(['totalSize']));

        foreach ($without as $statement) {
            $at = array_search($statement, $with, true);
            $this->assertNotFalse($at, "The page with its total still runs: {$statement}");
            unset($with[$at]);
        }
        $this->assertCount(2, $with, 'The total adds its time limit and its count, and nothing is read again.');
        $this->assertStringContainsString('statement_timeout', (string) array_values($with)[0]);
        $this->assertStringContainsString('count(*)', (string) array_values($with)[1]);
    }

    public function test_a_real_rollback_still_empties_what_the_request_has_read(): void
    {
        $memo = $this->app->make(RequestMemo::class);
        $connection = $this->app->make(ConnectionInterface::class);
        $reads = 0;
        $read = static function () use (&$reads): int {
            return ++$reads;
        };
        $memo->begin();
        try {
            $memo->one('test', 1, $read);
            $connection->beginTransaction();
            $memo->rollBackReads(static function () use ($connection): void {
                $connection->rollBack();
            });
            $memo->one('test', 1, $read);
            $this->assertSame(1, $reads, 'A rollback of reads alone keeps what was read.');

            $connection->beginTransaction();
            $connection->rollBack();
            $memo->one('test', 1, $read);
            $this->assertSame(2, $reads, 'Any other rollback empties it.');
        } finally {
            $memo->end();
        }
    }

    /**
     * The statements something ran, by their SQL with the values bound in.
     *
     * @param  \Closure(): mixed  $work  What runs.
     * @return list<string>
     */
    private function statementsOf(\Closure $work): array
    {
        $statements = new \ArrayObject;
        DB::listen(static function (QueryExecuted $query) use ($statements): void {
            $statements->append($query->sql);
        });
        $work();

        // The listener stays for the test; what it hears later is not returned.
        /** @var list<string> */
        return $statements->getArrayCopy();
    }
}
