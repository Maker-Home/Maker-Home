<?php

declare(strict_types=1);

namespace Tests;

/**
 * One PHPUnit run's own world, as the server's test runs have theirs (docs/codingStandards.md, Unit and
 * integration tests). The frontend has no database, so a run is a name, a temp directory and a log.
 *
 * Each run takes a unique name, `mh_frontrun_<hex>`, which keys everything it owns, so any number of
 * runs can go at once on one machine:
 *
 * - a temp directory of its own, exported as `TMPDIR` before anything asks for the temp directory, so
 *   every `sys_get_temp_dir()` and `tempnam()` in the run lands inside it;
 * - Laravel's storage folder (`LARAVEL_STORAGE_PATH`) and its cache files inside that directory, so a
 *   run never writes into the checkout or into a service's volume; the session files are there too;
 * - a log file there too, which the run's environment names (`MH_LOG_WRITE=file`, `MH_LOG_FILE`);
 * - the frontend's own environment block with values made for the run: a session store key, a key, a
 *   client secret, and addresses under `.test`, which no test reaches, since every call is faked.
 *
 * The run holds an exclusive lock on `run.lock` in its directory for its whole life, taken before the
 * directory has the run's name. When a run ends it removes its directory, after copying its log to
 * `referenceFrontend/tests/testLog`; a run that was killed is cleared by the next run to start, which
 * removes a directory of the prefix only once it can take that directory's lock. With `MH_TEST_KEEP=1`
 * the run is named `mh_frontkeep_<hex>`, outside the reaper's prefix, and nothing is removed.
 */
final class TestRun
{
    /** The prefix of every run's name. */
    public const string PREFIX = 'mh_frontrun_';

    /** The prefix of a run kept with MH_TEST_KEEP. */
    public const string KEEP_PREFIX = 'mh_frontkeep_';

    /** The prefix a run's directory has while it is made and locked, which the reaper never looks at. */
    private const string STARTING_PREFIX = 'mh_frontstart_';

    /** The lock file inside each run's temp directory. */
    private const string LOCK_FILE = 'run.lock';

    private static ?self $current = null;

    private bool $finished = false;

    /** The open lock file, held for the run's life. */
    private ?\SplFileObject $directoryLock = null;

    /**
     * @param  string  $name  The run's name.
     * @param  string  $temporaryDirectory  The run's temp directory.
     * @param  bool  $keep  Whether to leave everything in place at the end.
     * @param  string  $publishedLog  Where the log is copied when the run ends.
     */
    private function __construct(
        public readonly string $name,
        public readonly string $temporaryDirectory,
        public readonly bool $keep,
        private readonly string $publishedLog,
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
        $suffix = bin2hex(random_bytes(6));
        $name = ($keep ? self::KEEP_PREFIX : self::PREFIX).$suffix;
        $base = rtrim((string) (getenv('TMPDIR') ?: '/tmp'), '/');

        self::reapDirectories($base);

        // Made and locked under a name the reaper never looks at, and only then given the run's name, so
        // another run's reaper can never find the directory unlocked.
        $directory = $base.'/'.$name;
        $starting = $base.'/'.self::STARTING_PREFIX.$suffix;
        if (! mkdir($starting, 0700)) {
            throw new \RuntimeException('The test run could not make its temp directory '.$directory.'.');
        }
        $run = new self($name, $directory, $keep, $publishedLog);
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
            'MH_LOG_LEVEL' => 'debug',
            'MH_SESSION_STORE_KEY' => bin2hex(random_bytes(32)),
            'MH_API_URL' => 'https://api.mh.test',
            'MH_SIGN_IN_URL' => 'https://signin.mh.test',
            'MH_FRONTEND_KEY' => 'mhk_testFront_'.bin2hex(random_bytes(16)),
            'MH_CLIENT_ID' => 'testClient'.bin2hex(random_bytes(6)),
            'MH_CLIENT_SECRET' => bin2hex(random_bytes(20)),
            'MH_SOURCE_URL' => 'https://source.mh.test/makerhome',
            'MH_FRONT_ADDRESS_HEADER' => '',
            'MH_FRONTEND_ADDRESSES' => 'http://localhost',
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
     * End the run: publish the log, then remove the temp directory unless the run is kept.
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
            fwrite(STDERR, 'MH_TEST_KEEP: the run '.$this->name.' was kept: its temp directory '.$this->temporaryDirectory.".\n");

            return;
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
            // Another process removed part of the tree under the walk; what is left goes at the next run.
        }
        @rmdir($directory);
    }
}
