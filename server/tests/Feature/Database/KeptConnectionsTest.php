<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A connection kept open between requests is handed on clean (config/database.php): a transaction a
 * request left open on it is rolled back when the request ends, so the next request on that connection
 * does not run inside it. A connection that is not kept is left as it is.
 */
final class KeptConnectionsTest extends TestCase
{
    public function test_a_transaction_left_open_on_a_kept_connection_is_rolled_back_when_the_request_ends(): void
    {
        $default = DB::connection();
        $kept = 'kept'.bin2hex(random_bytes(4));
        $config = $default->getConfig();
        config(['database.connections.'.$kept => [...$config, 'options' => [\PDO::ATTR_PERSISTENT => true], 'application_name' => $kept]]);
        $keptConnection = DB::connection($kept);
        $keptConnection->beginTransaction();
        $keptConnection->beginTransaction();
        $default->beginTransaction();

        try {
            $this->app->terminate();

            $this->assertSame(0, $keptConnection->transactionLevel());
            $this->assertFalse($keptConnection->getPdo()->inTransaction());
            $this->assertSame(1, $default->transactionLevel(), 'A connection that is not kept is left as it is.');
        } finally {
            $default->rollBack(0);
            DB::purge($kept);
        }
    }
}
