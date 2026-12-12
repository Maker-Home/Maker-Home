<?php

declare(strict_types=1);

namespace Tests\Support\Announcements;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Jobs\Broadcasts\SendDueBroadcasts;
use App\Services\Integrations\PluginFolders;
use App\Support\Api\PlainHttp;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Tests\Support\StaticSettings;

/**
 * A process of its own that calls the announcements at the same moment as others, for the tests of two calls
 * at once (docs/design.md MSG-12, API-4): it boots the application afresh against the run's database, under
 * the settings' defaults with the values the test gives in their place, reading the plugin folder the test
 * gives, where its own transport is, with the clock stopped at the moment the test gives where it gives one,
 * says `ready` on a line of its own and waits at the gate, a session lock the test holds. Then it sends the
 * call through the HTTP kernel with the caller's real credential and the headers it is given, a post where
 * the test names no method and path, and prints the status it was answered with, a space, and the answer's
 * body; or, where the test asks for the send of the broadcasts due, runs that job as the scheduler does, and
 * prints `0 {}`.
 */
final class ConcurrentAnnouncementPost
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{body?: array<string, mixed>, headers?: array<string, string>, method?: string, path?: string, sendDue?: bool, at?: string, settings: array<string, string>, pluginFolder: string, address: string, gate: string}  $call  The call or the send of the broadcasts due, the clock, the settings and the plugin folder, and the gate.
     */
    public static function command(array $call): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($call, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, wait at the gate and send the call, or run the send of the broadcasts due.
     *
     * @param  string  $call  The call, as JSON.
     *
     * @throws \RuntimeException When the call is not given, or the gate did not open within a minute.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        $sendDue = is_array($given) && ($given['sendDue'] ?? false) === true;
        if (! is_array($given) || (! $sendDue && ! is_array($given['headers'] ?? null)) || ! is_string($given['gate'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        if (is_string($given['at'] ?? null)) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse($given['at']));
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $values = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        foreach (is_array($given['settings'] ?? null) ? $given['settings'] : [] as $name => $value) {
            $values[(string) $name] = (string) $value;
        }
        $app->instance(SettingsReader::class, new StaticSettings($values));
        if (is_string($given['pluginFolder'] ?? null)) {
            $app->instance(PluginFolders::class, new PluginFolders([$given['pluginFolder']], $app->make(LoggerInterface::class)));
        }
        $server = ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'REMOTE_ADDR' => (string) ($given['address'] ?? ''), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (is_array($given['headers'] ?? null) ? $given['headers'] : [] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = (string) $value;
        }
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').(is_string($given['path'] ?? null) ? $given['path'] : '/api/v1/announcements'),
            is_string($given['method'] ?? null) ? $given['method'] : 'POST',
            [],
            [],
            [],
            $server,
            json_encode($given['body'] ?? [], JSON_THROW_ON_ERROR),
        );
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($given['gate'], 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($given['gate']);
        if ($sendDue) {
            $app->call([new SendDueBroadcasts, 'handle']);
            fwrite(STDOUT, '0 {}');

            return;
        }
        $response = $app->make(HttpKernel::class)->handle($request);
        fwrite(STDOUT, $response->getStatusCode().' '.(string) $response->getContent());
    }
}
