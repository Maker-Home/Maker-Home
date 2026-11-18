<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Tests\Support\StaticSettings;

/**
 * A process of its own that scans a code at a class's check-in at the same moment as another, as a phone
 * that reads one code twice does, for the tests of things sent together. Started as `php -r` with the
 * run's environment; once booted it says `ready` and waits at the gate, a session lock the test holds,
 * then sends the scan through the HTTP kernel with the caller's headers, and prints the status it was
 * answered with, a space, and the refusal's code or `checkedIn`.
 */
final class ConcurrentScan
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{eventId: string, meetingId: string, code: string, headers: array<string, string>, waiverKey: string, gate: string}  $call  The scan, and the gate.
     */
    public static function command(array $call): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($call, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, wait at the gate and send the scan.
     *
     * @param  string  $call  The scan, as JSON.
     *
     * @throws \RuntimeException When the call is not given, or the gate did not open within a minute.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_string($given['eventId'] ?? null) || ! is_string($given['meetingId'] ?? null) || ! is_string($given['code'] ?? null)
            || ! is_array($given['headers'] ?? null) || ! is_string($given['waiverKey'] ?? null) || ! is_string($given['gate'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[RegistrationSettings::WAIVER_AGREEMENT] = $given['waiverKey'];
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($given['headers'] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = (string) $value;
        }
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').'/api/v1/events/'.$given['eventId'].'/checkIns',
            'POST',
            [],
            [],
            [],
            $server,
            json_encode(['credential' => $given['code'], 'meetingId' => $given['meetingId']], JSON_THROW_ON_ERROR),
        );
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($given['gate'], 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($given['gate']);
        $response = $app->make(HttpKernel::class)->handle($request);
        $body = json_decode((string) $response->getContent(), true);
        $code = is_array($body) && is_array($body['error'] ?? null) ? (string) ($body['error']['code'] ?? '') : 'checkedIn';
        fwrite(STDOUT, $response->getStatusCode().' '.$code);
    }
}
