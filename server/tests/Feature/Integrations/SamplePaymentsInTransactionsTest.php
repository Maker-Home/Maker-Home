<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Services\Integrations\OwnPluginCache;
use App\Services\Integrations\PluginClaims;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Database\TransactionTry;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\PostgresConnection;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\TransactionalPaymentPlugin;
use Tests\TestRun;
use Tests\Unit\Integrations\SamplePaymentsTest;

/**
 * The sample payment plugin passes its suite as it runs at the stage (docs/design.md INT-5, INT-6):
 * over the memory the registry gives a plugin, which keeps a value only once the transaction it was
 * asked in has ended ({@see OwnPluginCache}, {@see AfterTransactions}), with each call made inside a
 * transaction of the run's database, as a request's or a job's is. A plugin that read back what it had
 * just kept would find nothing there, and fail. No application is booted: the memory is given the one
 * connection its transactions are waited on.
 */
final class SamplePaymentsInTransactionsTest extends SamplePaymentsTest
{
    private PostgresConnection $connection;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        TestRun::current()->prepareDatabase();
        $database = (string) getenv('MH_DB');
        $this->connection = new PostgresConnection(
            new \PDO('pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.$database, (string) getenv('MH_DB_USERNAME'), (string) getenv('MH_DB_PASSWORD'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]),
            $database,
            '',
            ['name' => 'run'],
        );
        $this->connection->setTransactionManager(new DatabaseTransactionsManager);
        $connections = new ConnectionResolver(['run' => $this->connection]);
        $connections->setDefaultConnection('run');
        $store = new ArrayStore;
        $memory = new OwnPluginCache(new Repository($store), new AfterTransactions($connections, new TransactionTry), 1, new PluginClaims($store));
        $this->context = new PluginContext('SamplePayments', new PluginSettings([]), new MemoryPluginStore, $memory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->disconnect();
        parent::tearDown();
    }

    /**
     * The sample over the registry's memory, each call made in a transaction.
     */
    #[\Override]
    protected function plugin(): PaymentInterface
    {
        return new TransactionalPaymentPlugin(parent::plugin(), $this->connection);
    }
}
