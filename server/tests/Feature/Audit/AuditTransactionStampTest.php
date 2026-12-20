<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Services\Audit\AuditChainVerifier;
use App\Support\Audit\ChainVerdict;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * Every entry one commit writes carries the transaction's id (docs/design.md AUD-1): the entries of one
 * transaction share it, those of a savepoint released inside it as well, a savepoint rolled back leaves
 * nothing of its own behind, each commit has an id of its own, and the chain covers the id as it covers
 * every other column (AUD-6).
 */
final class AuditTransactionStampTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->swap(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
    }

    public function test_the_records_of_one_transaction_share_its_id_and_two_transactions_have_two(): void
    {
        [$first, $second] = DB::transaction(static fn (): array => [Things::create(['name' => 'stamped one']), Things::create(['name' => 'stamped two'])]);
        $third = DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'stamped three']));

        $one = $this->stampOf($first);

        $this->assertMatchesRegularExpression('/\A[0-9A-Za-z]{16}\z/', $one);
        $this->assertSame($one, $this->stampOf($second));
        $this->assertNotSame($one, $this->stampOf($third));
    }

    public function test_a_nested_transaction_shares_the_outer_id_and_one_rolled_back_leaves_nothing_behind(): void
    {
        [$outer, $inner, $kept] = DB::transaction(static function (): array {
            $outer = Things::create(['name' => 'outer']);
            $inner = DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'inner']));
            try {
                DB::transaction(static function (): never {
                    Things::create(['name' => 'rolled back']);

                    throw new \RuntimeException('Rolled back on purpose.');
                });
            } catch (\RuntimeException) {
                // The savepoint is rolled back; the outer transaction goes on.
            }

            return [$outer, $inner, Things::create(['name' => 'after the rollback'])];
        });
        $next = DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'next']));

        $stamp = $this->stampOf($outer);

        $this->assertSame($stamp, $this->stampOf($inner), 'A released savepoint\'s entries are the outer transaction\'s.');
        $this->assertSame($stamp, $this->stampOf($kept));
        $this->assertSame(3, DB::table('audit_entries')->where('transaction_id', $stamp)->count(), 'The rolled-back savepoint wrote nothing under the stamp.');
        $this->assertSame(1, DB::table('audit_entries')->where('transaction_id', $this->stampOf($next))->count(), 'The next commit has an id of its own and nothing left over.');
    }

    public function test_the_chain_covers_the_transactions_id(): void
    {
        DB::transaction(static fn (): array => [Things::create(['name' => 'chained one']), Things::create(['name' => 'chained two'])]);
        $place = (int) DB::table('audit_entries')->max('sequence');

        $whole = $this->app->make(AuditChainVerifier::class)->verify();
        $moved = $this->tampered("UPDATE audit_entries SET transaction_id = 'AAAAAAAAAAAAAAAA' WHERE sequence = {$place}");

        $this->assertTrue($whole->isWhole(), (string) $whole->reason);
        $this->assertSame($place, $moved->brokenAt);
        $this->assertStringContainsString('was changed', (string) $moved->reason);
    }

    /**
     * The transaction id of the one entry of a record.
     *
     * @param  AuditedThing  $thing  The record.
     */
    private function stampOf(AuditedThing $thing): string
    {
        $stamps = DB::table('audit_entries')->where('record_public_id', $thing->public_id)->pluck('transaction_id')->all();
        $this->assertCount(1, $stamps);
        $this->assertIsString($stamps[0]);

        return $stamps[0];
    }

    /**
     * Walk the chain after one tampering statement, then undo it, as only the database's own access could:
     * on the connection's raw handle, the refusing triggers switched off, in a transaction rolled back.
     *
     * @param  string  $statement  The tampering, one statement.
     */
    private function tampered(string $statement): ChainVerdict
    {
        $pdo = DB::connection()->getPdo();
        $pdo->beginTransaction();
        try {
            $pdo->exec('ALTER TABLE audit_entries DISABLE TRIGGER USER');
            $pdo->exec($statement);

            return $this->app->make(AuditChainVerifier::class)->verify();
        } finally {
            $pdo->rollBack();
        }
    }
}
