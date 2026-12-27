<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\BeforeClass;
use Tests\TestCase;
use Tests\TestRun;

/**
 * Runs every test of a class against one database of the class's own, made and migrated before its first
 * test and dropped after its last, so that what the class commits (the samples loaded, a fixture's fixed key
 * or pass) never reaches the run's database, which every later session of the run shares, and nothing another
 * class left reaches the class.
 *
 * The tests of the class share the database as they would share the run's: each loads what it needs, and a
 * load after the first finds what an earlier test of the class made. A class whose tests each need an empty
 * database takes {@see DatabaseOfItsOwn} instead.
 */
trait ClassDatabaseOfItsOwn
{
    /** The database the class's tests run on, from before its first test to after its last; null outside. */
    private static ?string $classDatabase = null;

    /**
     * Make the class's database beside the run's, migrate it as the run's is migrated, and point every
     * application made until the session ends (and every process a test starts) at it.
     *
     * The run's own database is migrated first where no test has migrated it yet, since the first test of
     * the class would otherwise take the class's database for the run's.
     */
    #[BeforeClass]
    public static function makeClassDatabase(): void
    {
        $run = TestRun::current();
        $run->prepareDatabase();
        if ($run->claimMigration()) {
            self::migrateDatabase($run->name);
        }
        $name = $run->besideDatabase();
        try {
            self::migrateDatabase($name);
        } catch (\Throwable $failure) {
            $run->dropBesideDatabase($name);

            throw $failure;
        }
        self::$classDatabase = $name;
        $run->useDatabase($name);
    }

    /**
     * Point the environment back at the run's database and drop the class's.
     */
    #[AfterClass]
    public static function dropClassDatabase(): void
    {
        $run = TestRun::current();
        $run->useDatabase($run->name);
        if (self::$classDatabase !== null) {
            $run->dropBesideDatabase(self::$classDatabase);
            self::$classDatabase = null;
        }
    }

    /**
     * Migrate a database of the run on an application of its own, whose connections are closed when it is
     * done, and point the environment back at the run's database.
     *
     * @param  string  $database  The run's database, or one made beside it.
     *
     * @throws \RuntimeException When the migrations fail.
     */
    private static function migrateDatabase(string $database): void
    {
        $run = TestRun::current();
        $run->useDatabase($database);
        try {
            /** @var Application $app */
            $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
            /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
            $console = $app->make(Kernel::class);
            $console->bootstrap();
            $console->rerouteSymfonyCommandEvents();
            $migrated = $app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--force' => true]));
            $output = $console->output();
            if ($migrated === 0) {
                TestCase::setRunCurrency($app);
            }
            foreach ($app->make('db')->getConnections() as $connection) {
                $connection->disconnect();
            }
            // Booting it set the framework's error and exception handlers outside any test; they go with
            // it, so the class's first test starts with the handlers every test starts with.
            HandleExceptions::flushState();
            if ($migrated !== 0) {
                throw new \RuntimeException('The database '.$database.' did not migrate: '.$output);
            }
        } finally {
            $run->useDatabase($run->name);
        }
    }
}
