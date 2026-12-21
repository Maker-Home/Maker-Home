<?php

declare(strict_types=1);

namespace Tests;

/**
 * One PHPUnit run's own world (docs/codingStandards.md, Unit and integration tests).
 *
 * Each run takes a unique name, `mh_testrun_<hex>`, which keys everything it owns, so any number of runs
 * can go at once on one machine and one database server:
 *
 * - a temp directory of its own, exported as `TMPDIR` before anything asks for the temp directory, so
 *   every `sys_get_temp_dir()` and `tempnam()` in the run and its child processes lands inside it;
 * - Laravel's storage folder (`LARAVEL_STORAGE_PATH`) and its cache files inside that directory, so a run
 *   never writes into the checkout or into a service's volume;
 * - a log file there too, which the run's environment names (`MH_LOG_WRITE=file`, `MH_LOG_FILE`);
 * - a master key of its own, made for the run, so no test leans on a key from the environment;
 * - for the Feature suite, a database of the run's name, made and migrated once, when the first test
 *   that needs it starts ({@see TestCase});
 * - for a test whose world must hold nothing another test left, a database beside it, `<run's name><hex>`,
 *   made empty on asking and dropped when the test is done or the run ends ({@see self::besideDatabase()}).
 *
 * Nothing a run makes outlives it, a database a test made beside the run's among them: any database of the
 * run's name and a suffix is the run's. The run holds a lock for its whole life: an exclusive file lock on
 * `run.lock` in its temp directory, taken before the directory has the run's name and let go only once
 * the directory is gone, and, once it has a database, a PostgreSQL advisory lock of its name on a
 * connection of its own. The operating system and the database server drop both the moment the
 * process dies, however it dies. So when a run ends, short of being killed, it drops its database and
 * removes its directory; and a run that was killed is cleared by the next run to start: a directory or a
 * database of the prefix whose lock can be taken has no living owner, and the reaper takes the lock
 * before it removes anything, so a live run's world is never touched. The log is copied to
 * `server/tests/testLog` as the run ends, so the last run's log is always in one known place.
 *
 * With `MH_TEST_KEEP=1` the run is named `mh_testkeep_<hex>`, outside the reaper's prefix, and nothing
 * is removed, for looking at afterwards; drop it by hand when done.
 */
final class TestRun
{
    /** The prefix of every run's name. */
    public const string PREFIX = 'mh_testrun_';

    /** The prefix of a run kept with MH_TEST_KEEP. */
    public const string KEEP_PREFIX = 'mh_testkeep_';

    /** The server's address in every run, whatever the machine's environment says. */
    public const string SERVER_URL = 'https://server.localhost:8192';

    /** The prefix a run's directory has while it is made and locked, which the reaper never looks at. */
    private const string STARTING_PREFIX = 'mh_teststart_';

    /** The lock file inside each run's temp directory. */
    private const string LOCK_FILE = 'run.lock';

    private static ?self $current = null;

    private bool $finished = false;

    private bool $migrated = false;

    /** The open lock file, held for the run's life. */
    private ?\SplFileObject $directoryLock = null;

    /** The connection that holds the database lock and drops databases; null until the run has one. */
    private ?\PDO $databaseLock = null;

    /** @var list<string> The databases made beside the run's and not dropped yet. */
    private array $besideDatabases = [];

    /** How many databases have been made beside the run's, which names the next. */
    private int $besideMade = 0;

    /**
     * @param  string  $name  The run's name, which is also its database's name.
     * @param  string  $temporaryDirectory  The run's temp directory.
     * @param  bool  $keep  Whether to leave everything in place at the end.
     * @param  string  $publishedLog  Where the log is copied when the run ends.
     * @param  array<string, string>  $database  How to reach the database server, as the environment gave
     *                                           it before the run pointed MH_DB at its own database.
     */
    private function __construct(
        public readonly string $name,
        public readonly string $temporaryDirectory,
        public readonly bool $keep,
        private readonly string $publishedLog,
        private readonly array $database,
    ) {}

    /**
     * Claim a name and a temp directory, clear what dead runs left there, point the run's environment at
     * its own world, and arrange the end.
     *
     * Must run before anything calls `sys_get_temp_dir()`: PHP keeps the first answer, so `TMPDIR` set
     * here takes effect only if this is the first use.
     *
     * @param  string  $publishedLog  Where the log is copied when the run ends.
     *
     * @throws \RuntimeException When the directory cannot be made or locked, or the temp directory was
     *                           already read.
     */
    public static function start(string $publishedLog): self
    {
        $keepValue = (string) getenv('MH_TEST_KEEP');
        $keep = $keepValue !== '' && $keepValue !== '0';
        $name = ($keep ? self::KEEP_PREFIX : self::PREFIX).bin2hex(random_bytes(6));
        $base = rtrim((string) (getenv('TMPDIR') ?: '/tmp'), '/');

        self::reapDirectories($base);

        // Made and locked under a name the reaper never looks at, and only then given the run's name, so
        // another run's reaper can never find the directory unlocked.
        $directory = $base.'/'.$name;
        $starting = $base.'/'.self::STARTING_PREFIX.substr($name, strlen($keep ? self::KEEP_PREFIX : self::PREFIX));
        if (! mkdir($starting, 0700)) {
            throw new \RuntimeException('The test run could not make its temp directory '.$directory.'.');
        }
        $database = [];
        foreach (['MH_DB_HOSTNAME', 'MH_DB_PORT', 'MH_DB_USERNAME', 'MH_DB_PASSWORD'] as $variableName) {
            $database[$variableName] = (string) getenv($variableName);
        }
        $run = new self($name, $directory, $keep, $publishedLog, $database);
        $run->directoryLock = $run->lockDirectory($starting);
        if (! rename($starting, $directory)) {
            throw new \RuntimeException('The test run could not name its temp directory '.$directory.'.');
        }

        putenv('TMPDIR='.$directory);
        if (rtrim(sys_get_temp_dir(), '/') !== $directory) {
            throw new \RuntimeException('The temp directory was read before the test bootstrap, or sys_temp_dir is set; runs would share temp files.');
        }

        $storage = $directory.'/storage';
        foreach (['app/private', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'bootstrapCache'] as $folder) {
            mkdir($storage.'/'.$folder, 0700, true);
        }
        $run->exportEnvironment([
            'MH_ENVIRONMENT' => 'testing',
            'MH_LOG_WRITE' => 'file',
            'MH_LOG_FILE' => $run->logFile(),
            'MH_DB' => $name,
            'MH_ENCRYPTION_KEY' => '1:'.bin2hex(random_bytes(32)),
            'MH_ENCRYPTION_KEY_PREVIOUS' => '',
            // No search engine: a run and the browser stage have none, and one database alone, the
            // development site's, writes the engine's collections.
            'MH_SEARCH_HOSTNAME' => '',
            'MH_SEARCH_KEY' => '',
            // The server's own address and certificate are the run's, so no test leans on the machine's:
            // a server reached by a name, which offers passkeys, and no certificate of its own.
            'MH_SERVER_URL' => self::SERVER_URL,
            'MH_SERVER_CERTIFICATE' => '',
            'LARAVEL_STORAGE_PATH' => $storage,
            'APP_SERVICES_CACHE' => $storage.'/bootstrapCache/services.php',
            'APP_PACKAGES_CACHE' => $storage.'/bootstrapCache/packages.php',
            'APP_CONFIG_CACHE' => $storage.'/bootstrapCache/config.php',
            'APP_ROUTES_CACHE' => $storage.'/bootstrapCache/routes.php',
            'APP_EVENTS_CACHE' => $storage.'/bootstrapCache/events.php',
        ]);
        touch($run->logFile());

        if (function_exists('pcntl_async_signals')) {
            // exit() from a handler runs the shutdown functions; a bare signal would not.
            pcntl_async_signals(true);
            foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
                pcntl_signal($signal, static function (int $received): never {
                    exit(128 + $received);
                });
            }
        }
        // Registered from inside a shutdown function, so it runs after every other one.
        register_shutdown_function(static function () use ($run): void {
            register_shutdown_function([$run, 'finish']);
        });

        return self::$current = $run;
    }

    /**
     * The run this process is.
     *
     * @throws \LogicException When the bootstrap has not started one.
     */
    public static function current(): self
    {
        return self::$current ?? throw new \LogicException('No test run was started: run the suites through mh test phpunit.');
    }

    /**
     * The run's log file.
     */
    public function logFile(): string
    {
        return $this->temporaryDirectory.'/testLog';
    }

    /**
     * Make the run's database if it has none yet, after dropping every database a dead run left.
     *
     * @return bool Whether the database was made by this call, and so still needs its migrations.
     *
     * @throws \RuntimeException When the server cannot be reached or the database cannot be made.
     */
    public function prepareDatabase(): bool
    {
        if ($this->databaseLock !== null) {
            return false;
        }
        foreach ($this->database as $variableName => $value) {
            if ($value === '' && $variableName !== 'MH_DB_PASSWORD') {
                throw new \RuntimeException("The Feature suite needs {$variableName}: run it through mh test phpunit, which runs it in the server container.");
            }
        }
        $connection = new \PDO(
            'pgsql:host='.$this->database['MH_DB_HOSTNAME'].';port='.$this->database['MH_DB_PORT'].';dbname=postgres',
            $this->database['MH_DB_USERNAME'],
            $this->database['MH_DB_PASSWORD'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        if (! $this->tryLock($connection, $this->name)) {
            throw new \RuntimeException('The test run could not take its own database lock '.$this->name.'.');
        }
        $this->databaseLock = $connection;

        $found = $connection->prepare("SELECT datname FROM pg_database WHERE datname LIKE 'mh\\_testrun\\_%' AND datname <> :own");
        $found->execute(['own' => $this->name]);
        foreach ($found->fetchAll(\PDO::FETCH_COLUMN) as $otherName) {
            // A run's name is hex after the prefix; a database a test made beside it adds letters or hex of the
            // test's own, and is reaped as the run's is, under the lock of its own name.
            if (! is_string($otherName) || preg_match('/^'.self::PREFIX.'[0-9a-z]+$/', $otherName) !== 1) {
                continue;
            }
            if (! $this->tryLock($connection, $otherName)) {
                continue;
            }
            try {
                $connection->exec('DROP DATABASE IF EXISTS '.$this->quoted($otherName).' WITH (FORCE)');
            } finally {
                $this->unlock($connection, $otherName);
            }
        }

        $connection->exec('CREATE DATABASE '.$this->quoted($this->name));

        return true;
    }

    /**
     * Whether the run's database has had its migrations, and mark it so.
     *
     * @return bool True the first time it is asked, false after.
     */
    public function claimMigration(): bool
    {
        if ($this->migrated) {
            return false;
        }

        return $this->migrated = true;
    }

    /**
     * Make an empty database beside the run's, for a test whose world must hold nothing another test left,
     * under the lock of its name on the run's lock connection. Its name is the run's with hex after it, so a
     * dead run's is dropped by the next run's reaper as the run's own is.
     *
     * @return string The database's name.
     *
     * @throws \RuntimeException When the server cannot be reached or the database cannot be made.
     */
    public function besideDatabase(): string
    {
        $this->prepareDatabase();
        $connection = $this->databaseLock ?? throw new \RuntimeException('The test run has no lock connection.');
        $name = $this->name.dechex(++$this->besideMade);
        if (! $this->tryLock($connection, $name)) {
            throw new \RuntimeException('The test run could not take the lock of the database beside it, '.$name.'.');
        }
        $connection->exec('CREATE DATABASE '.$this->quoted($name));
        $this->besideDatabases[] = $name;

        return $name;
    }

    /**
     * Drop a database made beside the run's, and let go of its lock.
     *
     * @param  string  $name  A name {@see self::besideDatabase()} gave.
     */
    public function dropBesideDatabase(string $name): void
    {
        if ($this->databaseLock === null || ! in_array($name, $this->besideDatabases, true)) {
            return;
        }
        $this->databaseLock->exec('DROP DATABASE IF EXISTS '.$this->quoted($name).' WITH (FORCE)');
        $this->unlock($this->databaseLock, $name);
        $this->besideDatabases = array_values(array_diff($this->besideDatabases, [$name]));
    }

    /**
     * Point the environment's database at the run's own, or at one made beside it: an application made after
     * this reads it.
     *
     * @param  string  $name  The run's name, or a name {@see self::besideDatabase()} gave.
     *
     * @throws \LogicException When the name is neither.
     */
    public function useDatabase(string $name): void
    {
        if ($name !== $this->name && ! in_array($name, $this->besideDatabases, true)) {
            throw new \LogicException('The test run has no database '.$name.'.');
        }
        $this->exportEnvironment(['MH_DB' => $name]);
    }

    /**
     * End the run: publish the log, then drop the database and remove the temp directory unless the run
     * is kept.
     *
     * Called once, from the shutdown functions; not for a test to call.
     */
    public function finish(): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;

        // Copy, then rename over: runs ending together each land a whole file, and the last one wins.
        $staged = $this->publishedLog.'.'.$this->name;
        if (is_file($this->logFile()) && @copy($this->logFile(), $staged)) {
            @rename($staged, $this->publishedLog);
        }
        if ($this->keep) {
            fwrite(STDERR, 'MH_TEST_KEEP: the run '.$this->name.' was kept: its temp directory '.$this->temporaryDirectory
                .($this->databaseLock !== null ? ' and its database' : '').".\n");

            return;
        }
        if ($this->databaseLock !== null) {
            try {
                // Every database of the run's name and a suffix is the run's: those made beside it here, and any a
                // test made beside it whose own clean-up was never reached, as when a signal ends the run inside
                // the test's work, since exit() skips a finally block.
                $found = $this->databaseLock->prepare('SELECT datname FROM pg_database WHERE starts_with(datname, :own) AND datname <> :name');
                $found->execute(['own' => $this->name, 'name' => $this->name]);
                foreach ([...$this->besideDatabases, ...$found->fetchAll(\PDO::FETCH_COLUMN)] as $beside) {
                    if (is_string($beside) && preg_match('/^'.preg_quote($this->name, '/').'[0-9a-z]+$/', $beside) === 1) {
                        $this->databaseLock->exec('DROP DATABASE IF EXISTS '.$this->quoted($beside).' WITH (FORCE)');
                    }
                }
                $this->databaseLock->exec('DROP DATABASE IF EXISTS '.$this->quoted($this->name).' WITH (FORCE)');
            } catch (\PDOException $failure) {
                // The lock goes with this process, so the next run's reaper drops it.
                fwrite(STDERR, 'The test run could not drop its database; the next run will: '.$failure->getMessage()."\n");
            }
            $this->databaseLock = null;
        }
        // Removed while still locked, so another run's reaper never takes it for a dead run's half way.
        self::removeTree($this->temporaryDirectory);
        $this->directoryLock?->flock(LOCK_UN);
        $this->directoryLock = null;
    }

    /**
     * Remove the temp directory of every run whose owner is gone.
     *
     * @param  string  $base  The folder the run directories are made in.
     */
    private static function reapDirectories(string $base): void
    {
        foreach (glob($base.'/'.self::PREFIX.'*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (preg_match('/^'.self::PREFIX.'[0-9a-f]+$/', basename($directory)) !== 1) {
                continue;
            }
            try {
                $lock = new \SplFileObject($directory.'/'.self::LOCK_FILE, 'c');
            } catch (\RuntimeException) {
                continue;
            }
            if ($lock->flock(LOCK_EX | LOCK_NB)) {
                self::removeTree($directory);
            }
        }
    }

    /**
     * Open the run's lock file and hold it.
     *
     * @param  string  $directory  The run's temp directory.
     *
     * @throws \RuntimeException When the lock cannot be taken.
     */
    private function lockDirectory(string $directory): \SplFileObject
    {
        $lock = new \SplFileObject($directory.'/'.self::LOCK_FILE, 'c');
        if (! $lock->flock(LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('The test run could not lock its temp directory '.$directory.'.');
        }

        return $lock;
    }

    /**
     * Take the advisory lock of a run's name without waiting.
     *
     * @param  \PDO  $connection  The lock connection.
     * @param  string  $runName  The run whose lock is wanted.
     * @return bool Whether it was taken; false when its owner is alive.
     */
    private function tryLock(\PDO $connection, string $runName): bool
    {
        $statement = $connection->prepare('SELECT pg_try_advisory_lock(hashtextextended(:name, 0))::int');
        $statement->execute(['name' => $runName]);

        return (int) $statement->fetchColumn() === 1;
    }

    /**
     * Release the advisory lock of a run's name.
     *
     * @param  \PDO  $connection  The lock connection.
     * @param  string  $runName  The run whose lock is released.
     */
    private function unlock(\PDO $connection, string $runName): void
    {
        $statement = $connection->prepare('SELECT pg_advisory_unlock(hashtextextended(:name, 0))');
        $statement->execute(['name' => $runName]);
    }

    /**
     * A run's name as a quoted identifier. Names are checked to be the prefix and hex before they get here.
     *
     * @param  string  $runName  The name.
     */
    private function quoted(string $runName): string
    {
        return '"'.str_replace('"', '""', $runName).'"';
    }

    /**
     * Set the run's variables where `getenv()`, `$_SERVER` and `$_ENV` all see them.
     *
     * @param  array<string, string>  $variables  Name to value.
     */
    private function exportEnvironment(array $variables): void
    {
        foreach ($variables as $variableName => $value) {
            putenv($variableName.'='.$value);
            $_SERVER[$variableName] = $value;
            $_ENV[$variableName] = $value;
        }
    }

    /**
     * Delete a directory and everything in it; nothing when it is not there.
     *
     * @param  string  $directory  The directory.
     */
    private static function removeTree(string $directory): void
    {
        if (! is_dir($directory) || is_link($directory)) {
            return;
        }
        try {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($entries as $entry) {
                /** @var \SplFileInfo $entry */
                $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
        } catch (\UnexpectedValueException) {
            // Another process removed part of the tree under the walk; what is left goes below or at the next run.
        }
        @rmdir($directory);
    }
}
