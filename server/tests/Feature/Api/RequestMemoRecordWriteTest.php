<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Support\Api\RequestMemo;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;

/**
 * What a request that only reads has kept is forgotten the moment a record is written (P6, AUD-1): every
 * record is written by saving or deleting its model, and each save or delete empties the memo, so no fact
 * is answered from before a change, whoever made it; and the moment a transaction is rolled back, since
 * what was read inside it may not stand.
 */
final class RequestMemoRecordWriteTest extends ApiTestCase
{
    public function test_a_record_saved_or_deleted_and_a_transaction_rolled_back_empty_the_memo(): void
    {
        AuditTestTables::ensure();
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $memo = $this->app->make(RequestMemo::class);
        $reads = 0;
        $read = static function () use (&$reads): int {
            return ++$reads;
        };
        $memo->begin();
        try {
            $memo->one('area', 1, $read);
            $memo->one('area', 1, $read);
            $this->assertSame(1, $reads);

            $person = $this->app->make(PersonFixture::class)->withSignIn();
            $memo->one('area', 1, $read);
            $this->assertSame(2, $reads, 'A record saved empties the memo.');

            DB::transaction(static function () use ($person): void {
                $person->setAttribute('display_name', 'Another name');
                $person->save();
            });
            $memo->one('area', 1, $read);
            $memo->one('area', 1, $read);
            $this->assertSame(3, $reads, 'A record saved again empties it again, and keeping goes on.');

            DB::beginTransaction();
            $memo->one('area', 1, $read);
            DB::rollBack();
            $memo->one('area', 1, $read);
            $this->assertSame(4, $reads, 'A transaction rolled back empties it.');

            $thing = DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'kept for a while']));
            $memo->one('area', 1, $read);
            $memo->one('area', 1, $read);
            $this->assertSame(5, $reads);
            DB::transaction(static fn (): ?bool => $thing->delete());
            $memo->one('area', 1, $read);
            $this->assertSame(6, $reads, 'A record deleted empties it.');
        } finally {
            $memo->end();
        }
    }
}
