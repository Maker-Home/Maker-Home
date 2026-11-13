<?php

declare(strict_types=1);

namespace App\Console\Commands\Test;

use App\Console\Front\E2e\BrowserStage;
use App\Console\Front\E2e\StageRunFolder;
use App\Console\Front\E2e\StageState;
use App\Console\Front\E2e\StageStatus;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Tests\TestRun;

/**
 * `mh:test:stage <folder>`: holds one browser stage for `mh test e2e`, inside the server container, until
 * the run that asked for it ends ({@see BrowserStage}). Started by the front, never by hand.
 *
 * The stage's world is made the way a PHPUnit run makes its own ({@see TestRun}): a name, a temp
 * directory, Laravel's storage, a log and a master key of its own, the testing environment, and a
 * database of the run's name, which `mh:db:install` fills with every migration. On that database, on
 * free ports of the container's loopback, it starts the server under PHP's built-in web server, as
 * `artisan serve` runs it; the reference frontend the same way, with a short environment of its own and
 * nothing of the server's (docs/design.md OPS-21), calling the server on the loopback; and a queue
 * worker. It reports in the run's folder ({@see StageStatus}): starting, then ready with both addresses
 * as the browser names them (`server.localhost` and `frontend.localhost`, each with its port), or failed
 * with why.
 *
 * Then it watches. The front holds the folder's lock for as long as the run lasts ({@see
 * StageRunFolder}), so once the lock can be taken the run has ended or its front is gone; and a process
 * of the stage that stops ends the stage too. Either way it stops its three processes, publishes both
 * logs (`tests/e2e/serverLog` and `tests/e2e/frontendLog`), drops the database, removes the temp
 * directory and reports that it stopped. A signal ends it the same way, through the test run's own
 * handlers. Refused in production.
 */
#[Signature('mh:test:stage {folder : The run\'s folder under tests/e2e/runs/, made and locked by mh test e2e}')]
#[Description('Hold a browser stage until its run ends; started by mh test e2e, never by hand')]
final class StageCommand extends Command
{
    /** The server's name for the browser; Chromium sends every name ending in .localhost to the loopback. */
    public const string SERVER_HOST = 'server.localhost';

    /** The frontend's name for the browser. */
    public const string FRONTEND_HOST = 'frontend.localhost';

    /** The address both servers listen on: the container's loopback, which the Playwright container shares. */
    private const string LISTEN_ON = '127.0.0.1';

    /** How long a server may take to answer once started, in seconds. */
    private const float ANSWER_SECONDS = 30.0;

    /** How many free ports a server is tried on before the stage gives up: another process can take one first. */
    private const int PORT_TRIES = 3;

    /** How often the stage looks at the front's lock and its processes, in microseconds. */
    private const int WATCH_EVERY = 200_000;

    /** How long a process is given to end after SIGTERM, in seconds. */
    private const float STOP_GRACE_SECONDS = 5.0;

    /** The path every program the frontend runs is looked for in. */
    private const string SEARCH_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    /** Laravel's router for PHP's built-in web server, as `artisan serve` uses it, from an app's root. */
    private const string ROUTER = 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';

    /** PHP's options for every program of the stage: the debugger off, since nothing listens for it. */
    private const array PHP_OPTIONS = ['-d', 'xdebug.mode=off'];

    /** @var list<StageProcess> The stage's running programs. */
    private array $running = [];

    /** The last status reported. */
    private StageStatus $status;

    /** Whether the stage has been taken down. */
    private bool $takenDown = false;

    /**
     * Build the stage, hold it until the run ends, and take it down.
     *
     * @param  RuntimeEnvironment  $environment  Where this runs.
     * @param  Application  $app  The application, for its paths.
     */
    public function handle(RuntimeEnvironment $environment, Application $app): int
    {
        if ($environment->isProduction()) {
            $this->error('mh test e2e is for development and is refused in production; nothing was started.');

            return self::FAILURE;
        }
        $repository = dirname($app->basePath());
        $folder = $this->runFolder($repository);
        if ($folder === null) {
            $this->error('The folder is not a run\'s folder that mh test e2e made under tests/e2e/runs/.');

            return self::FAILURE;
        }
        $this->status = new StageStatus(StageState::Starting);
        $this->report($folder, $this->status);

        try {
            $run = TestRun::start($repository.'/'.BrowserStage::FOLDER.'/serverLog');
        } catch (\RuntimeException $failure) {
            $this->report($folder, $this->status->becoming(StageState::Stopped, 'its world could not be made: '.$failure->getMessage()));

            return self::FAILURE;
        }
        register_shutdown_function(function () use ($run, $folder, $repository): void {
            $this->takeDown($run, $folder, $repository, $this->status->reason ?? 'it was stopped by a signal');
        });

        $reason = $this->build($run, $app, $repository);
        if ($reason === null) {
            $this->report($folder, $this->status);
            $reason = $this->watch($folder);
        } else {
            $this->report($folder, $this->status->becoming(StageState::Failed, $reason));
        }
        $this->takeDown($run, $folder, $repository, $reason);

        return $reason === null ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Make the database, fill it, and start the server, the frontend and the worker. On success the
     * status is ready with both addresses.
     *
     * @param  TestRun  $run  The stage's world.
     * @param  Application  $app  The application, for its paths.
     * @param  string  $repository  The checkout's root.
     * @return ?string Null when the stage is up; otherwise why it is not.
     */
    private function build(TestRun $run, Application $app, string $repository): ?string
    {
        try {
            $run->prepareDatabase();
        } catch (\RuntimeException|\PDOException $failure) {
            return 'its database could not be made: '.$failure->getMessage();
        }
        $install = StageProcess::start('the install', [PHP_BINARY, ...self::PHP_OPTIONS, 'artisan', 'mh:db:install'], $app->basePath(), $run->temporaryDirectory.'/install.out');
        if ($install->wait() !== 0) {
            return "mh db install failed:\n".$install->lastLines();
        }

        $server = $this->serve('the server', fn (int $port): array => [
            'env', 'MH_SERVER_URL='.$this->address(self::SERVER_HOST, $port),
            PHP_BINARY, ...self::PHP_OPTIONS, '-S', self::LISTEN_ON.':'.$port, $app->basePath().'/'.self::ROUTER,
        ], $app->publicPath(), $run->temporaryDirectory.'/server.out');
        if (is_string($server)) {
            return $server;
        }

        $frontend = $repository.'/referenceFrontend';
        if (! is_file($frontend.'/'.self::ROUTER)) {
            return 'the reference frontend has no vendor/ to run with: start its container once, which installs it';
        }
        $frontendStorage = $this->frontendStorage($run);
        $sessionStoreKey = bin2hex(random_bytes(32));
        $frontendPort = $this->serve('the frontend', fn (int $port): array => [
            'env', '-i', ...$this->frontendEnvironment($run, $frontendStorage, $server, $sessionStoreKey),
            PHP_BINARY, ...self::PHP_OPTIONS, '-S', self::LISTEN_ON.':'.$port, $frontend.'/'.self::ROUTER,
        ], $frontend.'/public', $run->temporaryDirectory.'/frontend.out');
        if (is_string($frontendPort)) {
            return $frontendPort;
        }

        try {
            $this->running[] = StageProcess::start('the worker', [
                'env', 'MH_SERVER_URL='.$this->address(self::SERVER_HOST, $server),
                PHP_BINARY, ...self::PHP_OPTIONS, 'artisan', 'queue:work', '--sleep=1',
            ], $app->basePath(), $run->temporaryDirectory.'/worker.out');
        } catch (\RuntimeException $failure) {
            return $failure->getMessage();
        }

        $this->status = new StageStatus(StageState::Ready, $this->address(self::SERVER_HOST, $server), $this->address(self::FRONTEND_HOST, $frontendPort));

        return null;
    }

    /**
     * Start a server on a free port and wait for it to answer, trying another port when one was taken
     * between choosing it and binding it.
     *
     * @param  string  $name  What it is, for a person.
     * @param  \Closure(int): list<string>  $command  The command for a port.
     * @param  string  $directory  Where it runs: the app's public folder.
     * @param  string  $outputFile  Where what it writes is kept.
     * @return int|string The port it answers on, or why it never did.
     */
    private function serve(string $name, \Closure $command, string $directory, string $outputFile): int|string
    {
        $lastTried = null;
        for ($try = 1; $try <= self::PORT_TRIES; $try++) {
            $port = $this->freePort();
            if ($port === null) {
                return 'no free port could be found';
            }
            try {
                $process = StageProcess::start($name, $command($port), $directory, $outputFile);
            } catch (\RuntimeException $failure) {
                return $failure->getMessage();
            }
            $this->running[] = $process;
            if ($this->answers($process, $port)) {
                return $port;
            }
            $process->stop(self::STOP_GRACE_SECONDS);
            array_pop($this->running);
            $lastTried = $process;
        }

        return "{$name} never answered:\n".$lastTried->lastLines();
    }

    /**
     * Watch the run until it ends.
     *
     * @param  string  $folder  The run's folder.
     * @return ?string Null when the run ended; why the stage stopped when one of its processes did.
     */
    private function watch(string $folder): ?string
    {
        while (! StageRunFolder::frontIsGone($folder)) {
            foreach ($this->running as $process) {
                if (! $process->isRunning()) {
                    return "{$process->name} stopped:\n".$process->lastLines();
                }
            }
            usleep(self::WATCH_EVERY);
        }

        return null;
    }

    /**
     * Stop the processes, publish the frontend's log, end the test run, which publishes the server's log,
     * drops the database and removes the temp directory, and report the stage stopped. Once only.
     *
     * @param  TestRun  $run  The stage's world.
     * @param  string  $folder  The run's folder.
     * @param  string  $repository  The checkout's root.
     * @param  ?string  $reason  Why the stage stopped by itself; null when the run ended.
     */
    private function takeDown(TestRun $run, string $folder, string $repository, ?string $reason): void
    {
        if ($this->takenDown) {
            return;
        }
        $this->takenDown = true;
        foreach ($this->running as $process) {
            $process->stop(self::STOP_GRACE_SECONDS);
        }
        $this->running = [];
        $log = $run->temporaryDirectory.'/frontendLog';
        $published = $repository.'/'.BrowserStage::FOLDER.'/frontendLog';
        if (is_file($log) && @copy($log, $published.'.'.$run->name)) {
            @rename($published.'.'.$run->name, $published);
        }
        $run->finish();
        $this->report($folder, $this->status->becoming(StageState::Stopped, $reason));
    }

    /**
     * Report a status in the run's folder. A folder that is gone means its front is gone, and nobody is
     * left to tell.
     *
     * @param  string  $folder  The run's folder.
     * @param  StageStatus  $status  The status.
     */
    private function report(string $folder, StageStatus $status): void
    {
        $this->status = $status;
        try {
            $status->write($folder);
        } catch (\RuntimeException) {
            // The run's folder was removed: its front has gone, and the stage comes down by itself.
        }
    }

    /**
     * The run's folder named on the command line, when it is one that the front made and holds.
     *
     * @param  string  $repository  The checkout's root.
     */
    private function runFolder(string $repository): ?string
    {
        $folder = realpath($this->argument('folder'));
        $runs = realpath($repository.'/'.BrowserStage::FOLDER.'/'.BrowserStage::RUNS);
        if ($folder === false || $runs === false || dirname($folder) !== $runs
            || preg_match(StageRunFolder::NAME_PATTERN, basename($folder)) !== 1 || ! is_file($folder.'/'.StageRunFolder::LOCK_FILE)) {
            return null;
        }

        return $folder;
    }

    /**
     * Whether a server started answers on its port before it stops or the time runs out.
     *
     * @param  StageProcess  $process  The server.
     * @param  int  $port  Its port.
     */
    private function answers(StageProcess $process, int $port): bool
    {
        $deadline = microtime(true) + self::ANSWER_SECONDS;
        while ($process->isRunning() && microtime(true) < $deadline) {
            $connection = @stream_socket_client('tcp://'.self::LISTEN_ON.':'.$port, $errorCode, $errorText, 0.2);
            if ($connection !== false) {
                fclose($connection);

                return true;
            }
            usleep(self::WATCH_EVERY / 4);
        }

        return false;
    }

    /**
     * A port free on the loopback now, as the system chooses one.
     */
    private function freePort(): ?int
    {
        $socket = @stream_socket_server('tcp://'.self::LISTEN_ON.':0', $errorCode, $errorText);
        if ($socket === false) {
            return null;
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        return $port > 0 ? $port : null;
    }

    /**
     * A server's address for the browser.
     *
     * @param  string  $host  Its name.
     * @param  int  $port  Its port.
     */
    private function address(string $host, int $port): string
    {
        return 'http://'.$host.':'.$port;
    }

    /**
     * The frontend's storage folder inside the stage's temp directory, with the folders Laravel writes in.
     *
     * @param  TestRun  $run  The stage's world.
     */
    private function frontendStorage(TestRun $run): string
    {
        $storage = $run->temporaryDirectory.'/frontendStorage';
        foreach (['app', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'bootstrapCache'] as $inside) {
            @mkdir($storage.'/'.$inside, 0700, true);
        }

        return $storage;
    }

    /**
     * The frontend's whole environment, as `env -i` gives it: its own short block (docs/design.md
     * OPS-20, OPS-21) and nothing of the server's. Its key and its client are placeholders, since the
     * stage's database registers neither; its session store's key is the stage's own.
     *
     * @param  TestRun  $run  The stage's world.
     * @param  string  $storage  Its storage folder.
     * @param  int  $serverPort  The server's port.
     * @param  string  $sessionStoreKey  The key of its session store, 64 hex digits.
     * @return list<string> Each variable as `NAME=value`.
     */
    private function frontendEnvironment(TestRun $run, string $storage, int $serverPort, string $sessionStoreKey): array
    {
        $variables = [
            'PATH' => self::SEARCH_PATH,
            'HOME' => '/tmp',
            'TMPDIR' => $run->temporaryDirectory,
            'MH_ENVIRONMENT' => 'testing',
            'MH_API_URL' => $this->address(self::LISTEN_ON, $serverPort),
            'MH_SIGN_IN_URL' => $this->address(self::SERVER_HOST, $serverPort),
            'MH_FRONTEND_KEY' => 'mhk_stageFront_'.bin2hex(random_bytes(16)),
            'MH_CLIENT_ID' => 'stageFrontendClient',
            'MH_CLIENT_SECRET' => bin2hex(random_bytes(16)),
            'MH_SESSION_STORE_KEY' => $sessionStoreKey,
            'MH_SOURCE_URL' => 'https://example.org/source',
            'MH_FRONT_ADDRESS_HEADER' => '',
            'MH_LOG_WRITE' => 'file',
            'MH_LOG_FILE' => $run->temporaryDirectory.'/frontendLog',
            'MH_LOG_LEVEL' => 'debug',
            'LARAVEL_STORAGE_PATH' => $storage,
            'APP_SERVICES_CACHE' => $storage.'/bootstrapCache/services.php',
            'APP_PACKAGES_CACHE' => $storage.'/bootstrapCache/packages.php',
            'APP_CONFIG_CACHE' => $storage.'/bootstrapCache/config.php',
            'APP_ROUTES_CACHE' => $storage.'/bootstrapCache/routes.php',
            'APP_EVENTS_CACHE' => $storage.'/bootstrapCache/events.php',
        ];

        return array_map(static fn (string $variableName, string $value): string => $variableName.'='.$value, array_keys($variables), array_values($variables));
    }
}
