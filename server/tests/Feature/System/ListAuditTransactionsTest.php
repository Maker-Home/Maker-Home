<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;

/**
 * The operation listAuditTransactions (docs/design.md AUD-1, AUD-7): the trail by transaction, newest
 * first, each transaction whole with its entries in order, paged by transaction, under the entries' own
 * permission, and one transaction found by its id.
 */
final class ListAuditTransactionsTest extends SystemTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
    }

    public function test_the_trail_is_read_a_page_of_whole_transactions_at_a_time_newest_first(): void
    {
        $actor = FakeActorContext::person($this->ids->next()->value);
        $made = [];
        foreach (['first', 'second', 'third'] as $act) {
            $made[$act] = $this->app->make(ActorContext::class)->actingAs($actor, static fn (): array => DB::transaction(
                static fn (): array => [Things::create(['name' => $act.' one']), Things::create(['name' => $act.' two'])],
            ));
        }
        [, $as] = $this->person([Permission::SystemAuditEntryView]);

        $first = $this->callOperation('GET', '/api/v1/auditTransactions?actorPersonId='.$actor->personId.'&limit=2&returnTotalSize=true', headers: $as);
        $second = $this->callOperation('GET', '/api/v1/auditTransactions?actorPersonId='.$actor->personId.'&limit=2&cursor='.$first->json('nextCursor'), headers: $as);

        $first->assertStatus(200);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertSame(3, $first->json('totalSize'), 'The total counts transactions, not entries.');
        $this->assertNull($second->json('nextCursor'));
        /** @var list<array{id: string, entryCount: int, entriesTruncated: bool, record: array{id: string}, entries: list<array{transactionId: string, record: array{id: string}}>}> $read */
        $read = [...(array) $first->json('items'), ...(array) $second->json('items')];
        $this->assertSame(
            [[$made['third'][0]->public_id, $made['third'][1]->public_id], [$made['second'][0]->public_id, $made['second'][1]->public_id], [$made['first'][0]->public_id, $made['first'][1]->public_id]],
            array_map(static fn (array $transaction): array => array_map(static fn (array $entry): string => $entry['record']['id'], $transaction['entries']), $read),
            'Newest first, each transaction whole, its entries oldest first.',
        );
        foreach ($read as $transaction) {
            $this->assertSame(2, $transaction['entryCount']);
            $this->assertFalse($transaction['entriesTruncated']);
            $this->assertSame($transaction['entries'][0]['record']['id'], $transaction['record']['id'], 'The record is the first entry\'s.');
            $this->assertSame([$transaction['id'], $transaction['id']], array_column($transaction['entries'], 'transactionId'));
        }
    }

    public function test_one_transaction_is_found_by_its_id_and_the_list_asks_the_entries_permission(): void
    {
        $actor = FakeActorContext::person($this->ids->next()->value);
        $this->app->make(ActorContext::class)->actingAs($actor, static fn (): array => DB::transaction(static fn (): array => [Things::create(['name' => 'found one']), Things::create(['name' => 'found two'])]));
        $other = $this->app->make(ActorContext::class)->actingAs($actor, static fn (): AuditedThing => DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'not asked'])));
        $stamp = (string) DB::table('audit_entries')->where('record_public_id', $other->public_id)->value('transaction_id');
        [, $as] = $this->person([Permission::SystemAuditEntryView]);
        [, $without] = $this->person([Permission::SystemSettingView]);

        $found = $this->callOperation('GET', '/api/v1/auditTransactions?transactionId='.$stamp, headers: $as);
        $refused = $this->callOperation('GET', '/api/v1/auditTransactions?transactionId='.$stamp, headers: $without);

        $found->assertStatus(200);
        $this->assertSame([$stamp], array_column((array) $found->json('items'), 'id'));
        $this->assertSame([$other->public_id], array_map(static fn (array $entry): string => $entry['record']['id'], (array) $found->json('items.0.entries')));
        $refused->assertStatus(403);
        $this->assertStringNotContainsString('not asked', (string) $refused->getContent());
    }

    public function test_a_transaction_longer_than_a_page_answers_its_first_page_of_entries_and_says_so(): void
    {
        $actor = FakeActorContext::person($this->ids->next()->value);
        $made = $this->app->make(ActorContext::class)->actingAs($actor, static fn (): array => DB::transaction(
            static fn (): array => [Things::create(['name' => 'long one']), Things::create(['name' => 'long two']), Things::create(['name' => 'long three'])],
        ));
        [, $as] = $this->person([Permission::SystemAuditEntryView]);

        $long = $this->callOperation('GET', '/api/v1/auditTransactions?actorPersonId='.$actor->personId.'&limit=2', headers: $as)->assertStatus(200);

        $this->assertSame([$made[0]->public_id, $made[1]->public_id], array_map(static fn (array $entry): string => $entry['record']['id'], (array) $long->json('items.0.entries')), 'The first entries, in order.');
        $this->assertSame(3, $long->json('items.0.entryCount'));
        $this->assertTrue($long->json('items.0.entriesTruncated'));
    }

    public function test_a_record_found_in_a_transaction_longer_than_a_page_is_among_the_entries_answered(): void
    {
        $actor = FakeActorContext::person($this->ids->next()->value);
        $made = $this->app->make(ActorContext::class)->actingAs($actor, static fn (): array => DB::transaction(
            static fn (): array => [Things::create(['name' => 'early one']), Things::create(['name' => 'early two']), Things::create(['name' => 'asked for'])],
        ));
        $asked = $made[2];
        $type = (string) DB::table('audit_entries')->where('record_public_id', $asked->public_id)->value('record_type');
        [, $as] = $this->person([Permission::SystemAuditEntryView]);

        $found = $this->callOperation('GET', '/api/v1/auditTransactions?recordType='.$type.'&recordId='.$asked->public_id.'&limit=2', headers: $as)->assertStatus(200);

        $this->assertSame([$asked->public_id, $made[0]->public_id], array_map(static fn (array $entry): string => $entry['record']['id'], (array) $found->json('items.0.entries')), 'What was asked for first, then the rest in order.');
        $this->assertSame(3, $found->json('items.0.entryCount'));
        $this->assertTrue($found->json('items.0.entriesTruncated'));
    }
}
