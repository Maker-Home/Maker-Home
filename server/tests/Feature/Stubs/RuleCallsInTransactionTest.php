<?php

declare(strict_types=1);

namespace Tests\Feature\Stubs;

use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\PriceVerdict;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\PriceDenialReason;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Stubs\RuleCalls;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A rule against a real database (docs/design.md INT-10): one whose read fails inside the caller's
 * transaction, where PostgreSQL aborts the transaction at the failed statement, so the rule is asked under
 * a savepoint and that savepoint is rolled back before the denial is answered, and the caller's next
 * statement and its commit still work; and one that writes, whose write is undone whatever it answers,
 * inside a transaction or with none open.
 */
final class RuleCallsInTransactionTest extends TestCase
{
    public function test_what_a_rule_writes_is_rolled_back_though_it_answers_with_or_without_a_transaction(): void
    {
        $calls = $this->app->make(RuleCalls::class);
        $database = $this->app->make(ConnectionInterface::class);
        $key = 'sampleRuleWrite'.bin2hex(random_bytes(6));
        $rule = new readonly class($database, $key) implements PriceRule
        {
            /**
             * @param  ConnectionInterface  $database  What it writes to.
             * @param  string  $key  The row it writes.
             */
            public function __construct(private ConnectionInterface $database, private string $key) {}

            /**
             * Its name.
             */
            #[\Override]
            public function name(): string
            {
                return 'sampleWritingRule';
            }

            /**
             * A write, and an answer.
             *
             * @param  DueItem  $item  The line.
             * @param  int  $position  The line's position.
             * @param  PriceRequest  $request  The request.
             */
            #[\Override]
            public function adjust(DueItem $item, int $position, PriceRequest $request): PriceVerdict
            {
                $this->database->table('cache')->insert(['key' => $this->key.$this->database->transactionLevel(), 'value' => 'written', 'expiration' => 2000000000]);

                return PriceVerdict::priced();
            }
        };
        $item = new DueItem(InvoiceLineType::Fee, 'sampleFee', 'A sample fee', new Money(500, 'USD'));
        $request = new PriceRequest([$item], now()->toDateString());

        $alone = $calls->price($rule, $item, 0, $request);
        $inside = DB::transaction(static fn (): PriceVerdict => $calls->price($rule, $item, 0, $request));

        $this->assertFalse($alone->isDenied());
        $this->assertFalse($inside->isDenied());
        $this->assertSame(0, $database->table('cache')->where('key', 'like', $key.'%')->count(), 'Neither write was kept.');
        $this->assertSame(0, $database->transactionLevel());
    }

    public function test_a_rule_whose_query_fails_leaves_the_callers_transaction_usable(): void
    {
        $calls = $this->app->make(RuleCalls::class);
        $database = $this->app->make(ConnectionInterface::class);
        $rule = new readonly class($database) implements PriceRule
        {
            /**
             * @param  ConnectionInterface  $database  What it reads.
             */
            public function __construct(private ConnectionInterface $database) {}

            /**
             * Its name.
             */
            #[\Override]
            public function name(): string
            {
                return 'sampleBrokenReadRule';
            }

            /**
             * A read of a table that is not there.
             *
             * @param  DueItem  $item  The line.
             * @param  int  $position  The line's position.
             * @param  PriceRequest  $request  The request.
             */
            #[\Override]
            public function adjust(DueItem $item, int $position, PriceRequest $request): PriceVerdict
            {
                $this->database->select('select * from sample_table_nobody_made');

                return PriceVerdict::priced();
            }
        };
        $item = new DueItem(InvoiceLineType::Fee, 'sampleFee', 'A sample fee', new Money(500, 'USD'));

        $after = DB::transaction(static function () use ($calls, $rule, $item, $database): array {
            $verdict = $calls->price($rule, $item, 0, new PriceRequest([$item], now()->toDateString()));
            $level = $database->transactionLevel();
            $read = $database->selectOne('select 41 + 1 as answer');

            return [$verdict, $level, $read->answer ?? null];
        });

        $this->assertSame(PriceDenialReason::RuleFailed, $after[0]->reason);
        $this->assertSame(1, $after[1], 'The savepoint is gone and the caller is back at its own level.');
        $this->assertSame(42, $after[2], 'The caller reads after the denial, inside the same transaction.');
        $this->assertSame(0, $database->transactionLevel(), 'The caller committed.');
    }
}
