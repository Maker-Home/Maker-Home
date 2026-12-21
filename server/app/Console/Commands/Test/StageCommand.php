<?php

declare(strict_types=1);

namespace App\Console\Commands\Test;

use App\Console\Front\E2e\BrowserStage;
use App\Console\Front\E2e\StageRunFolder;
use App\Console\Front\E2e\StageState;
use App\Console\Front\E2e\StageStatus;
use App\Support\Api\PlainHttp;
use App\Support\Database\RuntimeEnvironment;
use App\Support\FrontendPaths;
use App\Support\Hooks\HookQueue;
use App\Support\JobQueue\LongQueue;
use App\Support\Payments\PaymentsQueue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Hidden;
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
 * `artisan serve` runs it, but with the environment where Laravel reads its storage path ({@see
 * BuiltInServer}), so neither app writes into the checkout; the reference frontend the same way, with a
 * short environment of its own and nothing of the server's ({@see FrontendEnvironment}), calling the
 * server on the loopback, and registered on the server as a client with its key, through the stage's
 * fixture address, so a person can sign in through it ({@see FrontendCredentials}) and a link in a message opens
 * it; and a queue worker. Each is tied to this process ({@see StageProcess}), so none outlives it. It reports in the
 * run's folder ({@see StageStatus}): starting, then ready with both addresses as the browser names them
 * (`server.localhost` and `frontend.localhost`, each with its port), or failed with why. Ready means
 * answered: the server's health address and the frontend's home page have each answered 200, and the
 * worker is still running.
 *
 * Then it watches. The front holds the folder's run lock for as long as the run lasts ({@see
 * StageRunFolder}), so once that lock can be taken the run has ended or its front is gone; and a process
 * of the stage that stops ends the stage too. Either way it stops its three processes, publishes both
 * logs (`tests/e2e/serverLog` and `tests/e2e/frontendLog`), drops the database, removes the temp
 * directory and reports that it stopped. A signal ends it the same way, and so does a failure no step
 * caught, each named as the reason. Refused in production, and hidden from the command list.
 */
#[Hidden]
#[Signature('mh:test:stage {folder : The run\'s folder under tests/e2e/runs/, made and locked by mh test e2e}')]
#[Description('Hold a browser stage until its run ends; started by mh test e2e, never manually')]
final class StageCommand extends Command
{
    /** The server's name for the browser; Chromium sends every name ending in .localhost to the loopback. */
    public const string SERVER_HOST = 'server.localhost';

    /** The frontend's name for the browser. */
    public const string FRONTEND_HOST = 'frontend.localhost';

    /** The address both servers listen on: the container's loopback, which the Playwright container shares. */
    private const string LISTEN_ON = '127.0.0.1';

    /** How long a server may take to answer once started, in seconds. */
    private const float RESPONSE_SECONDS = 30.0;

    /** How long one request to a server starting may take, in seconds. */
    private const float REQUEST_SECONDS = 5.0;

    /** Where the server is asked whether it is up. */
    private const string SERVER_RESPONDS_AT = '/api/v1/health';

    /** Where the frontend is asked whether it is up. */
    private const string FRONTEND_RESPONDS_AT = '/';

    /** The frontend's return address, the path its sign-in comes back to. */
    private const string FRONTEND_RETURNS_TO = FrontendPaths::SIGN_IN_RETURN;

    /** How many free ports a server is tried on before the stage gives up: another process can take one first. */
    private const int PORT_TRIES = 3;

    /** How often the stage looks at the front's lock and its processes, in microseconds. */
    private const int WATCH_EVERY = 200_000;

    /** How long a process is given to end after SIGTERM, in seconds. */
    private const float STOP_GRACE_SECONDS = 5.0;

    /** The signals that end the holder. */
    private const array SIGNALS = [SIGINT, SIGTERM, SIGHUP];

    /**
     * The memory production gives its worker (production/compose.yml): PHP's limit, and the use in
     * megabytes past which Laravel's worker stops after a job. A worker that runs every type of job loads
     * more of the code than PHP's default limit holds.
     */
    public const array WORKER_MEMORY = ['memory_limit=512M', 450];

    /** The memory production gives its long worker, in the same two parts. */
    public const array LONG_WORKER_MEMORY = ['memory_limit=1G', 900];

    /** @var list<StageProcess> The stage's running programs. */
    private array $running = [];

    /** The last status reported. */
    private StageStatus $status;

    /** Whether the stage has been taken down. */
    private bool $takenDown = false;

    /** The signal that ended the holder; null while none has. */
    private ?int $endedBySignal = null;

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
            $run = TestRun::start($repository.'/'.BrowserStage::FOLDER.'/'.BrowserStage::SERVER_LOG);
        } catch (\Throwable $failure) {
            $this->report($folder, $this->status->becoming(StageState::Stopped, 'its world could not be created: '.$failure->getMessage()));

            return self::FAILURE;
        }
        $this->line("The stage's run is {$run->name}.");
        $this->catchSignals();
        register_shutdown_function(function () use ($run, $folder, $repository): void {
            $this->takeDown($run, $folder, $repository, $this->unexpectedEnd());
        });

        try {
            $reason = $this->build($run, $app, $repository);
            if ($reason === null) {
                $this->report($folder, $this->status);
                $reason = $this->watch($folder);
            } else {
                $this->report($folder, $this->status->becoming(StageState::Failed, $reason));
            }
        } catch (\Throwable $failure) {
            $reason = 'it failed: '.$failure->getMessage().' ('.$failure::class.' at '.$failure->getFile().':'.$failure->getLine().')';
            $this->report($folder, $this->status->becoming(StageState::Failed, $reason));
        }
        $this->takeDown($run, $folder, $repository, $reason);

        return $reason === null ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Record the signal that ends the holder, so the stage it takes down names it, and end through the
     * shutdown functions as the test run's own handlers do.
     */
    private function catchSignals(): void
    {
        if (! function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        foreach (self::SIGNALS as $signal) {
            pcntl_signal($signal, function (int $received): never {
                $this->endedBySignal = $received;
                exit(128 + $received);
            });
        }
    }

    /**
     * Why the holder is ending when it did not reach its own take-down: a signal, or a failure of PHP.
     */
    private function unexpectedEnd(): string
    {
        if ($this->endedBySignal !== null) {
            return "it was stopped by signal {$this->endedBySignal}";
        }
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR], true)) {
            return "PHP stopped it: {$error['message']} at {$error['file']}:{$error['line']}";
        }

        return 'it ended before it took the stage down';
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
            return 'its database could not be created: '.$failure->getMessage();
        }
        $install = StageProcess::start('the install', [PHP_BINARY, ...BuiltInServer::PHP_OPTIONS, 'artisan', 'mh:db:install'], $app->basePath(), $run->temporaryDirectory.'/install.out');
        if ($install->wait() !== 0) {
            return "mh db install failed:\n".$install->lastLines();
        }

        // The browser and the frontend reach it with no TLS, inside the container, as the web server's `direct` listener is reached.
        $serverRouter = BuiltInServer::listenerRouter($run->temporaryDirectory, $app->basePath(), PlainHttp::DIRECT_LISTENER);
        $server = $this->serve('the server', fn (int $port): array => BuiltInServer::command(
            self::LISTEN_ON.':'.$port, $serverRouter, ['MH_SERVER_URL='.$this->url(self::SERVER_HOST, $port), FrontendEnvironment::ASK_REAUTHENTICATION],
        ), $app->publicPath(), $run->temporaryDirectory.'/server.out', self::SERVER_HOST, self::SERVER_RESPONDS_AT);
        if (is_string($server)) {
            return $server;
        }

        // Started before the frontend, so one that fails as it boots has had that long to show it.
        $serverUrl = $this->url(self::SERVER_HOST, $server);
        $worker = StageProcess::start('the worker', self::workerCommand($serverUrl, false), $app->basePath(), $run->temporaryDirectory.'/worker.out');
        $this->running[] = $worker;
        // Long jobs, import runs among them, go by a queue connection of their own, with a worker of their own.
        $this->running[] = StageProcess::start('the long worker', self::workerCommand($serverUrl, true), $app->basePath(), $run->temporaryDirectory.'/longWorker.out');

        $frontend = $repository.'/referenceFrontend';
        if (! is_file(BuiltInServer::router($frontend))) {
            return 'the reference frontend has no vendor/ to run with: start its container once, which installs it';
        }
        $frontendStorage = $this->frontendStorage($run);
        $sessionStoreKey = bin2hex(random_bytes(32));
        $credentials = FrontendCredentials::fresh();
        $environment = FrontendEnvironment::variables(
            $run->temporaryDirectory,
            $frontendStorage,
            $this->url(self::LISTEN_ON, $server),
            $sessionStoreKey,
            $credentials,
        );
        // The frontend's own address is known once its port is, and is the origin of its return address.
        $frontendPort = $this->serve('the frontend', fn (int $port): array => FrontendEnvironment::command(
            [...$environment, 'MH_FRONTEND_ORIGINS='.$this->url(self::FRONTEND_HOST, $port)], self::LISTEN_ON.':'.$port, $frontend,
        ), $frontend.'/public', $run->temporaryDirectory.'/frontend.out', self::FRONTEND_HOST, self::FRONTEND_RESPONDS_AT);
        if (is_string($frontendPort)) {
            return $frontendPort;
        }
        $frontendUrl = $this->url(self::FRONTEND_HOST, $frontendPort);
        $registered = $this->runFixture($server, FrontendCredentials::FIXTURE_PATH, $credentials->fixtureBody($frontendUrl.self::FRONTEND_RETURNS_TO));
        if ($registered !== null) {
            return 'the frontend was not registered on the server: '.$registered;
        }

        foreach ($this->running as $process) {
            if (! $process->isRunning()) {
                return "{$process->name} stopped as the stage started:\n".$process->lastLines();
            }
        }
        $this->status = new StageStatus(StageState::Ready, $this->url(self::SERVER_HOST, $server), $this->url(self::FRONTEND_HOST, $frontendPort));

        return null;
    }

    /**
     * Start a server on a free port and wait for it to answer 200, trying another port when one was
     * taken between choosing it and binding it.
     *
     * @param  string  $name  What it is, for a person.
     * @param  \Closure(int): list<string>  $command  The command for a port.
     * @param  string  $directory  Where it runs: the app's public folder.
     * @param  string  $outputFile  Where what it writes is kept.
     * @param  string  $host  Its name, sent as the Host of the request that asks it.
     * @param  string  $path  The address it is asked at.
     * @return int|string The port it answers on, or why it does not.
     */
    private function serve(string $name, \Closure $command, string $directory, string $outputFile, string $host, string $path): int|string
    {
        $lastTried = null;
        for ($try = 1; $try <= self::PORT_TRIES; $try++) {
            $port = $this->freePort();
            if ($port === null) {
                return 'no free port could be found';
            }
            $process = StageProcess::start($name, $command($port), $directory, $outputFile);
            $this->running[] = $process;
            $answer = $this->getResponseStatus($process, $host, $port, $path);
            if ($answer === 200) {
                return $port;
            }
            if ($answer !== null) {
                return "{$name} answered {$path} with {$answer}, not 200:\n".$process->lastLines();
            }
            $process->stop(self::STOP_GRACE_SECONDS);
            array_pop($this->running);
            $lastTried = $process;
        }

        return "{$name} never answered:\n".$lastTried->lastLines();
    }

    /**
     * Run one fixture method on the stage's server, through its fixture address.
     *
     * @param  int  $serverPort  The server's port.
     * @param  string  $path  The fixture's address on the server.
     * @param  array<string, mixed>  $body  The body, `{"arguments": {...}}`.
     * @return ?string Null when it answered 200; otherwise what it answered.
     */
    private function runFixture(int $serverPort, string $path, array $body): ?string
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => 'Host: '.self::SERVER_HOST.':'.$serverPort."\r\nContent-Type: application/json\r\nAccept: application/json",
            'content' => json_encode($body, JSON_THROW_ON_ERROR),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => self::REQUEST_SECONDS,
        ]]);
        $answer = @file_get_contents('http://'.self::LISTEN_ON.':'.$serverPort.$path, false, $context);
        $headers = http_get_last_response_headers();
        if ($answer !== false && $headers !== null && preg_match('#^HTTP/\S+\s+200\b#', $headers[0] ?? '') === 1) {
            return null;
        }

        return ($headers[0] ?? 'no answer').' '.substr((string) $answer, 0, 500);
    }

    /**
     * Watch the run until it ends.
     *
     * @param  string  $folder  The run's folder.
     * @return ?string Null when the run ended; why the stage stopped when one of its processes did.
     */
    private function watch(string $folder): ?string
    {
        while (! StageRunFolder::runHasEnded($folder)) {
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
        $published = $repository.'/'.BrowserStage::FOLDER.'/'.BrowserStage::FRONTEND_LOG;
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
            || preg_match(StageRunFolder::NAME_PATTERN, basename($folder)) !== 1
            || ! is_file($folder.'/'.StageRunFolder::LOCK_FILE) || ! is_file($folder.'/'.StageRunFolder::RUN_LOCK_FILE)
            || StageRunFolder::runHasEnded($folder)) {
            return null;
        }

        return $folder;
    }

    /**
     * How a server started answers a GET, asked again until it answers, stops, or the time runs out.
     *
     * @param  StageProcess  $process  The server.
     * @param  string  $host  Its name, sent as the request's Host.
     * @param  int  $port  Its port.
     * @param  string  $path  The address asked.
     * @return ?int The status it answered with; null when it never answered.
     */
    private function getResponseStatus(StageProcess $process, string $host, int $port, string $path): ?int
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => 'Host: '.$host.':'.$port,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => self::REQUEST_SECONDS,
        ]]);
        $deadline = microtime(true) + self::RESPONSE_SECONDS;
        while ($process->isRunning() && microtime(true) < $deadline) {
            $body = @file_get_contents('http://'.self::LISTEN_ON.':'.$port.$path, false, $context);
            $headers = http_get_last_response_headers();
            if ($body !== false && $headers !== null && preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0] ?? '', $statusLine) === 1) {
                return (int) $statusLine[1];
            }
            usleep(self::WATCH_EVERY / 4);
        }

        return null;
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
    private function url(string $host, int $port): string
    {
        return 'http://'.$host.':'.$port;
    }

    /**
     * The command line of one of the stage's workers: the job queue's queues, or the long queue alone,
     * with the memory production gives that worker.
     *
     * @param  string  $serverUrl  The server's address, as the browser names it.
     * @param  bool  $long  Whether it is the long worker.
     * @return list<string>
     */
    public static function workerCommand(string $serverUrl, bool $long): array
    {
        [$limit, $stopAt] = $long ? self::LONG_WORKER_MEMORY : self::WORKER_MEMORY;
        $queue = $long
            ? [LongQueue::CONNECTION, '--queue='.LongQueue::CONNECTION]
            : ['--queue=default,'.HookQueue::DELIVERIES.','.PaymentsQueue::PLUGIN_CALLS];

        return [
            'env', 'MH_SERVER_URL='.$serverUrl, FrontendEnvironment::ASK_REAUTHENTICATION,
            PHP_BINARY, ...BuiltInServer::PHP_OPTIONS, '-d', $limit, 'artisan', 'queue:work', ...$queue, '--sleep=1', '--memory='.$stopAt,
        ];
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
}
