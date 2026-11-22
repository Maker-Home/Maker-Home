<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Services\RateLimits\AfterTransactions;
use App\Support\Database\TransactionTry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What waits for a transaction to end, when the transaction step rolls back a try it will run again
 * (docs/design.md SEC-7, API-28): a count is dropped, since the next try asks it again, and what is run after
 * the end whatever happens, an alert's post, still runs. A rollback that ends the call runs both.
 */
final class AfterTransactionsRunAgainTest extends TestCase
{
    public function test_a_count_is_dropped_at_the_rollback_of_a_try_run_again_and_a_post_is_kept(): void
    {
        $after = $this->app->make(AfterTransactions::class);
        $tries = $this->app->make(TransactionTry::class);
        $ran = [];

        DB::beginTransaction();
        $after->run(static function () use (&$ran): void {
            $ran[] = 'count';
        });
        $after->runAfterEnd(static function () use (&$ran): void {
            $ran[] = 'post';
        });
        $tries->endToRunAgain(static function (): void {
            DB::rollBack();
        });

        $this->assertSame(['post'], $ran);

        DB::beginTransaction();
        $after->run(static function () use (&$ran): void {
            $ran[] = 'count';
        });
        DB::rollBack();

        $this->assertSame(['post', 'count'], $ran);
    }
}
