<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that switches a plugin off, or holds it on as a write that depends on it does, at
 * the same moment as a write the test makes in its own process, for the tests of the two crossing
 * (docs/design.md INT-15). It boots the application afresh against the run's database, reads the test's
 * plugin folders, reads the settings' defaults with the values the test gives, connects, and says `ready`
 * and its connection's backend id on a line of their own, so the test can watch that connection wait.
 *
 * - `disable`: switches the plugin off as an admin would, in a transaction of its own, and prints
 *   `changed` or the refusal's code and, on a line of its own, its message.
 * - `disableHeld`: switches it off the same way and, once the change is made, says `held` on a line of its
 *   own and keeps the transaction open until the connection the test names comes to wait on a lock, or
 *   the time runs out; then commits, and prints `waited` or `alone`. A change refused prints its code.
 * - `hold`: reads the plugin's row under the shared lock a write takes, says `on` or `off` on a line of its
 *   own, keeps the transaction open until the test sends a line, or the time runs out, and prints
 *   `released` once it commits, or `timedOut`.
 */
final class ConcurrentPluginHold
{
    /** How long a process holds its transaction open for the test, in seconds. */
    private const float MOST_HOLD_SECONDS = 20.0;

    /** @var resource The process, which PHP has no declared type for. */
    private mixed $process;

    /** @var array<int, resource> Its standard input, output and error. */
    private array $pipes;

    /**
     * Start one.
     *
     * @param  array{work: string, folders: list<string>, pluginId: string, settings?: array<string, string>, watch?: int}  $work  What to do, where the test's plugin folders are, the settings that differ from their defaults, and the connection a held change waits for.
     *
     * @throws \RuntimeException When the process cannot be started.
     */
    public function __construct(array $work)
    {
        $command = 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($work, JSON_THROW_ON_ERROR), true).');';
        $process = proc_open([PHP_BINARY, '-r', $command], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        if (! is_resource($process)) {
            throw new \RuntimeException('The process did not start.');
        }
        $this->process = $process;
        $this->pipes = $pipes;
    }

    /**
     * The next line it says, with its line end; empty when it said nothing more.
     */
    public function line(): string
    {
        return (string) fgets($this->pipes[1]);
    }

    /**
     * The backend id of its connection, read from its `ready` line.
     *
     * @throws \RuntimeException When it did not say it was ready.
     */
    public function ready(): int
    {
        $ready = $this->line();
        if (preg_match('/^ready ([1-9][0-9]*)\n$/', $ready, $matched) !== 1) {
            throw new \RuntimeException('The process did not get ready: '.$ready.(string) stream_get_contents($this->pipes[2]));
        }

        return (int) $matched[1];
    }

    /**
     * Let a holding process commit.
     */
    public function release(): void
    {
        fwrite($this->pipes[0], "go\n");
        fflush($this->pipes[0]);
    }

    /**
     * Wait for it to end, and give what it said after the lines read, what it wrote as errors, and its
     * exit code.
     *
     * @return array{0: string, 1: string, 2: int}
     */
    public function finish(): array
    {
        fclose($this->pipes[0]);
        $said = (string) stream_get_contents($this->pipes[1]);
        $errors = (string) stream_get_contents($this->pipes[2]);
        fclose($this->pipes[1]);
        fclose($this->pipes[2]);

        return [$said, $errors, proc_close($this->process)];
    }

    /**
     * Whether a connection comes to wait on a lock, asked again until it does or the time runs out. The
     * locks are read afresh at each ask, inside a transaction or not.
     *
     * @param  ConnectionInterface  $connection  The connection that asks.
     * @param  int  $backend  The connection watched, as the server numbers it.
     */
    public static function waitsOnALock(ConnectionInterface $connection, int $backend): bool
    {
        $until = hrtime(true) + (int) (self::MOST_HOLD_SECONDS * 1e9);
        while (hrtime(true) < $until) {
            $waiting = $connection->scalar('SELECT count(*) FROM pg_locks WHERE NOT granted AND pid = ?', [$backend]);
            if (is_int($waiting) && $waiting > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Boot the application, say it is ready and do the work.
     *
     * @param  string  $work  What to do, as JSON.
     *
     * @throws \RuntimeException When the work is not given or its plugin is not found.
     */
    public static function run(string $work): void
    {
        $given = json_decode($work, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_string($given['work'] ?? null) || ! is_array($given['folders'] ?? null) || ! is_string($given['pluginId'] ?? null)) {
            throw new \RuntimeException('No work.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $app->instance(PluginFolders::class, new PluginFolders(array_values(array_map(strval(...), $given['folders'])), $app->make(LoggerInterface::class)));
        $app->forgetInstance(PluginRegistry::class);
        $values = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        foreach (is_array($given['settings'] ?? null) ? $given['settings'] : [] as $name => $value) {
            $values[(string) $name] = (string) $value;
        }
        $app->instance(SettingsReader::class, new StaticSettings($values));
        $plugin = $app->make(PluginRegistry::class)->find($given['pluginId']) ?? throw new \RuntimeException('The plugin is not there.');
        $connection = $app->make(ConnectionInterface::class);
        // Connected before it says ready: a connection made later could be missing from what the test reads.
        $backend = $connection->scalar('SELECT pg_backend_pid()');
        self::say('ready '.(is_int($backend) ? $backend : 0)."\n");
        match ($given['work']) {
            'disable' => self::disable($app, $connection, $plugin),
            'disableHeld' => self::disableHeld($app, $connection, $plugin, (int) ($given['watch'] ?? 0)),
            'hold' => self::hold($app, $connection, $plugin),
            default => throw new \RuntimeException('Unknown work.'),
        };
    }

    /**
     * Switch the plugin off, and say what came of it.
     *
     * @param  Application  $app  The application.
     * @param  ConnectionInterface  $connection  Its connection.
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private static function disable(Application $app, ConnectionInterface $connection, InstalledPlugin $plugin): void
    {
        $administration = $app->make(PluginAdministration::class);
        $result = $connection->transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($plugin, PluginState::Off));
        self::say($result instanceof Refusal ? $result->code->value."\n".$result->message : 'changed');
    }

    /**
     * Switch the plugin off, and hold the change open until the connection watched waits on a lock.
     *
     * @param  Application  $app  The application.
     * @param  ConnectionInterface  $connection  Its connection.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $watch  The connection watched.
     */
    private static function disableHeld(Application $app, ConnectionInterface $connection, InstalledPlugin $plugin, int $watch): void
    {
        $connection->beginTransaction();
        $result = $app->make(PluginAdministration::class)->changeState($plugin, PluginState::Off);
        if ($result instanceof Refusal) {
            $connection->rollBack();
            self::say($result->code->value);

            return;
        }
        self::say("held\n");
        $waited = self::waitsOnALock($connection, $watch);
        $connection->commit();
        self::say($waited ? 'waited' : 'alone');
    }

    /**
     * Hold the plugin on as a write does, until the test says to let go.
     *
     * @param  Application  $app  The application.
     * @param  ConnectionInterface  $connection  Its connection.
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private static function hold(Application $app, ConnectionInterface $connection, InstalledPlugin $plugin): void
    {
        $connection->beginTransaction();
        self::say($app->make(PluginRecords::class)->isOnForTransaction((int) $plugin->recordId) ? "on\n" : "off\n");
        $read = [STDIN];
        $none = null;
        $released = stream_select($read, $none, $none, (int) self::MOST_HOLD_SECONDS) === 1 && fgets(STDIN) === "go\n";
        $connection->commit();
        self::say($released ? 'released' : 'timedOut');
    }

    /**
     * Say something on the standard output, at once.
     *
     * @param  string  $text  What to say.
     */
    private static function say(string $text): void
    {
        fwrite(STDOUT, $text);
        fflush(STDOUT);
    }
}
