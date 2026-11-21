<?php

declare(strict_types=1);

namespace Tests\Support\Announcements;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Services\Integrations\PluginFolders;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Tests\Support\StaticSettings;

/**
 * A process of its own that posts one announcement at the same moment as others, for the test of one press
 * sent twice at once (docs/design.md MSG-12, API-4): it boots the application afresh against the run's
 * database, under the settings' defaults with the values the test gives in their place, reading the plugin
 * folder the test gives, where its own transport is, says `ready` on a line of its own and waits at the gate, a session
 * lock the test holds, then sends the post through the HTTP kernel with the caller's real token and the
 * idempotency key it is given, and prints the status it was answered with, a space, and the answer's body.
 */
final class ConcurrentAnnouncementPost
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{body: array<string, mixed>, headers: array<string, string>, settings: array<string, string>, pluginFolder: string, address: string, gate: string}  $call  The post, the settings and the plugin folder, and the gate.
     */
    public static function command(array $call): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($call, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, wait at the gate and send the post.
     *
     * @param  string  $call  The post, as JSON.
     *
     * @throws \RuntimeException When the post is not given, or the gate did not open within a minute.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_array($given['body'] ?? null) || ! is_array($given['headers'] ?? null) || ! is_string($given['gate'] ?? null)) {
            throw new \RuntimeException('No post.');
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
        $server = ['REMOTE_ADDR' => (string) ($given['address'] ?? ''), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($given['headers'] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = (string) $value;
        }
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').'/api/v1/announcements',
            'POST',
            [],
            [],
            [],
            $server,
            json_encode($given['body'], JSON_THROW_ON_ERROR),
        );
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($given['gate'], 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($given['gate']);
        $response = $app->make(HttpKernel::class)->handle($request);
        fwrite(STDOUT, $response->getStatusCode().' '.(string) $response->getContent());
    }
}
