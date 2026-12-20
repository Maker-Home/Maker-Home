<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Support\Api\PageRequest;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditTransactionPage;
use App\Support\Audit\AuditTransactionView;
use App\Support\PublicIdGenerator;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The trail read by transaction (docs/design.md AUD-1, AUD-7): an entry written before the trail kept
 * the transaction's id is a transaction of its own, found by its own id, and a person's history read by
 * transaction keeps the ceiling of the records one read follows (SEC-48).
 */
final class AuditTransactionReaderTest extends TestCase
{
    public function test_an_entry_with_no_transaction_id_is_a_transaction_of_its_own(): void
    {
        AuditTestTables::ensure();
        $actor = FakeActorContext::person($this->app->make(PublicIdGenerator::class)->next()->value);
        [$one, $two] = $this->app->make(ActorContext::class)->actingAs($actor, static fn (): array => DB::transaction(
            static fn (): array => [Things::create(['name' => 'before the stamp one']), Things::create(['name' => 'before the stamp two'])],
        ));
        $filter = new AuditFilter(actorPersonId: $actor->personId);
        $stamped = $this->transactions($filter);

        // An entry written before the column held no id: emptied as only the database's own access could, then put back.
        $pdo = DB::connection()->getPdo();
        $pdo->beginTransaction();
        try {
            $pdo->exec('ALTER TABLE audit_entries DISABLE TRIGGER USER');
            $pdo->exec("UPDATE audit_entries SET transaction_id = NULL WHERE record_public_id IN ('{$one->public_id}', '{$two->public_id}')");
            $alone = $this->transactions($filter);
            $ownId = (string) DB::table('audit_entries')->where('record_public_id', $two->public_id)->value('public_id');
            $byOwnId = $this->transactions(new AuditFilter(transactionId: $ownId));
        } finally {
            $pdo->rollBack();
        }

        $this->assertSame([[$one->public_id, $two->public_id]], self::records($stamped));
        $this->assertSame([[$two->public_id], [$one->public_id]], self::records($alone));
        $this->assertSame($alone[1]->entries[0]->id, $alone[1]->id, 'Its id is the entry\'s own.');
        $this->assertSame([[$two->public_id]], self::records($byOwnId));
    }

    public function test_a_persons_history_by_transaction_keeps_its_ceiling(): void
    {
        $holder = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Membership => $this->app->make(MembershipFixture::class)->inGoodStanding(null, $holder));
        $bounded = new MemoryLogger;

        $within = $this->page($this->app->make(AuditReader::class, ['recordCeiling' => 1, 'log' => $bounded]), $holder);
        $whole = $this->page($this->app->make(AuditReader::class, ['recordCeiling' => AuditReader::RECORD_CEILING, 'log' => new MemoryLogger]), $holder);

        $this->assertGreaterThan(0, $within->recordsNotFollowed, 'The page says the history was cut short.');
        $this->assertTrue($bounded->has('warning', "A person's history reached the ceiling of records followed"));
        $this->assertSame(0, $whole->recordsNotFollowed);
        $this->assertContains('person '.$holder->public_id, array_merge(...array_map(static fn (AuditTransactionView $transaction): array => array_map(static fn (AuditEntryView $entry): string => $entry->recordType.' '.$entry->recordId, $transaction->entries), $within->transactions)));
    }

    /**
     * The first page of the transactions a filter finds.
     *
     * @param  AuditFilter  $filter  The filter.
     * @return list<AuditTransactionView>
     */
    private function transactions(AuditFilter $filter): array
    {
        $page = $this->app->make(AuditReader::class)->readTransactions($filter, new FixedAuditReadAllowance(false));
        $this->assertInstanceOf(AuditTransactionPage::class, $page);

        return $page->transactions;
    }

    /**
     * The first page of everything about a person, by transaction.
     *
     * @param  AuditReader  $reader  The reader.
     * @param  Person  $person  The person.
     */
    private function page(AuditReader $reader, Person $person): AuditTransactionPage
    {
        $page = $reader->readTransactions(new AuditFilter(aboutPersonId: $person->public_id), new FixedAuditReadAllowance(false), new PageRequest(null, AuditReader::MAXIMUM_LIMIT));
        $this->assertInstanceOf(AuditTransactionPage::class, $page);

        return $page;
    }

    /**
     * The records of each transaction's entries, in order.
     *
     * @param  list<AuditTransactionView>  $transactions  The transactions.
     * @return list<list<string>>
     */
    private static function records(array $transactions): array
    {
        return array_map(static fn (AuditTransactionView $transaction): array => array_map(static fn (AuditEntryView $entry): string => $entry->recordId, $transaction->entries), $transactions);
    }
}
