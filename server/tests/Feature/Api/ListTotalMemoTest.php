<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Support\Api\RequestMemo;
use Illuminate\Database\ConnectionInterface;
use Tests\Feature\People\PeopleOperationsTestCase;

/** A list's count rolls back its reads alone, leaving what the request has read (API-5). */
final class ListTotalMemoTest extends PeopleOperationsTestCase
{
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
}
