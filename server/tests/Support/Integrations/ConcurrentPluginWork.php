<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Settings\SettingsStore;
use App\Support\Api\PlainHttp;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that does one piece of work about a plugin, for the tests of two such pieces released
 * together (INT-15, R213, R228): a signed call to the plugin's door through the HTTP kernel, as its sender
 * would send it, printing the status it was answered with; a state given to the plugin as an admin would,
 * printing `changed` or the refusal's code; or a text setting stored as an admin would, printing `stored` or
 * the refusal's code.
 *
 * It boots the application afresh against the run's database, reads the test's plugin folders, says `ready` on
 * a line of its own, waits at the gate, a session lock the test holds, and then does its work. A database
 * error is printed as `databaseError`, never thrown, so the test reads it as an outcome.
 */
final class ConcurrentPluginWork
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{work: string, gate: string, folders: list<string>, pluginId: string, state?: string, setting?: string, value?: string, body?: string, headers?: array<string, string>, address?: string}  $work  What to do, and where the test's plugin folders are: `work` is `call` (a signed call to the plugin's door through the HTTP kernel, as its sender would send it; prints the status it was answered with), `state` (the plugin given the state as an admin would; prints `changed` or the refusal's code) or `setting` (the text setting stored with the value as an admin would; prints `stored` or the refusal's code).
     */
    public static function command(array $work): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($work, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, say it is ready, wait at the gate and do the work.
     *
     * @param  string  $work  What to do, as JSON.
     *
     * @throws \RuntimeException When the work is not given, its plugin is not found, or the gate did not open within a minute.
     */
    public static function run(string $work): void
    {
        $given = json_decode($work, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_string($given['work'] ?? null) || ! is_string($given['gate'] ?? null) || ! is_array($given['folders'] ?? null) || ! is_string($given['pluginId'] ?? null)) {
            throw new \RuntimeException('No work.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(PluginFolders::class, new PluginFolders(array_values(array_map(strval(...), $given['folders'])), $app->make(LoggerInterface::class)));
        $app->forgetInstance(PluginRegistry::class);
        $plugin = $app->make(PluginRegistry::class)->find($given['pluginId']);
        if ($plugin === null) {
            throw new \RuntimeException('The plugin is not there.');
        }
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($given['gate'], 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($given['gate']);
        try {
            $outcome = match ($given['work']) {
                'call' => self::call($app, $given),
                'state' => self::state($app, $plugin, PluginState::from((string) ($given['state'] ?? ''))),
                'setting' => self::setting($app, (string) ($given['setting'] ?? ''), (string) ($given['value'] ?? '')),
                default => throw new \RuntimeException('Unknown work.'),
            };
        } catch (QueryException) {
            $outcome = 'databaseError';
        }
        fwrite(STDOUT, $outcome);
    }

    /**
     * Send the call.
     *
     * @param  Application  $app  The application.
     * @param  array<array-key, mixed>  $given  The work, with the call's body, headers and address.
     */
    private static function call(Application $app, array $given): string
    {
        $server = ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'REMOTE_ADDR' => (string) ($given['address'] ?? ''), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (is_array($given['headers'] ?? null) ? $given['headers'] : [] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = (string) $value;
        }
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').'/api/v1/plugins/'.(string) $given['pluginId'].'/incomingWebhooks',
            'POST',
            [],
            [],
            [],
            $server,
            (string) ($given['body'] ?? ''),
        );

        return (string) $app->make(HttpKernel::class)->handle($request)->getStatusCode();
    }

    /**
     * Give the plugin a state, as a person.
     *
     * @param  Application  $app  The application.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginState  $state  The state.
     */
    private static function state(Application $app, InstalledPlugin $plugin, PluginState $state): string
    {
        $administration = $app->make(PluginAdministration::class);
        $database = $app->make(ConnectionInterface::class);
        $result = $app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => $database->transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($plugin, $state)));

        return $result instanceof Refusal ? $result->code->value : 'changed';
    }

    /**
     * Store a text setting, as a person.
     *
     * @param  Application  $app  The application.
     * @param  string  $name  The setting.
     * @param  string  $value  Its value.
     *
     * @throws \RuntimeException When the setting is not declared.
     */
    private static function setting(Application $app, string $name, string $value): string
    {
        $store = $app->make(SettingsStore::class);
        $declaration = $store->declared($name) ?? throw new \RuntimeException('No such setting.');
        $database = $app->make(ConnectionInterface::class);
        $result = $app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => $database->transaction(static fn (): mixed => $store->set($declaration, $value)));

        return $result instanceof Refusal ? $result->code->value : 'stored';
    }
}
