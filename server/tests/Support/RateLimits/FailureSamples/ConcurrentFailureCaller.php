<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\PlainHttp;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Tests\Support\RateLimits\LimiterStore;
use Tests\Support\StaticSettings;

/**
 * A process of its own that makes one call of the public reading failure sample from an address, for the
 * tests of calls sent side by side: several run together against the run's database, each booting the
 * application afresh and counting in the database store, so their counts truly meet. Started as `php -r`
 * with the run's environment; once booted it says `ready` on a line of its own and waits at the first
 * gate, a session lock the test holds. A call that reaches its operation says `inside` on a line of its
 * own and, where it is to fail, waits at the second gate before it answers. Last it prints the status
 * of its answer.
 */
final class ConcurrentFailureCaller
{
    /**
     * The `php -r` code that starts one call.
     *
     * @param  string  $gate  The session lock to wait at before calling.
     * @param  string  $inside  The session lock a failing call waits at inside its operation.
     * @param  string  $address  The address it calls from.
     * @param  int  $failures  The class's failure number.
     * @param  bool  $fails  Whether the operation refuses the call.
     * @param  int  $at  The moment the call is made at, as a Unix time, the same for every call of one test.
     */
    public static function command(string $gate, string $inside, string $address, int $failures, bool $fails, int $at): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export($gate, true).', '.var_export($inside, true).', '
            .var_export($address, true).', '.$failures.', '.($fails ? 'true' : 'false').', '.$at.');';
    }

    /**
     * Boot the application, wait at the gate, make the call and print its status.
     *
     * @param  string  $gate  The session lock to wait at before calling.
     * @param  string  $inside  The session lock a failing call waits at inside its operation.
     * @param  string  $address  The address it calls from.
     * @param  int  $failures  The class's failure number.
     * @param  bool  $fails  Whether the operation refuses the call.
     * @param  int  $at  The moment the call is made at, as a Unix time: the clock stands there.
     *
     * @throws \RuntimeException When a gate did not open within a minute.
     */
    public static function run(string $gate, string $inside, string $address, int $failures, bool $fails, int $at): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC($at));
        /** @var Application $app */
        $app = require dirname(__DIR__, 4).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $values = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings($values);
        $settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), $failures);
        $app->instance(SettingsReader::class, $settings);
        LimiterStore::use($app, 'database');
        $script = FailureSamples::register($app);
        $locks = $app->make(NamedLock::class);
        $script->answer = $fails ? new Refusal(RefusalCode::InChargeElsewhere, 'No.', 'Refused on purpose.') : null;
        $script->first = static function () use ($locks, $inside, $fails): void {
            fwrite(STDOUT, "inside\n");
            fflush(STDOUT);
            if ($fails) {
                self::pass($locks, $inside);
            }
        };
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        self::pass($locks, $gate);
        $request = Request::create(FailureSamples::path(RateLimitClass::PublicReading), 'POST', server: ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'REMOTE_ADDR' => $address, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: '{"word":"any"}');
        fwrite(STDOUT, (string) $app->make(HttpKernel::class)->handle($request)->getStatusCode());
    }

    /**
     * Wait at a gate until the test opens it.
     *
     * @param  NamedLock  $locks  The locks.
     * @param  string  $gate  The gate.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    private static function pass(NamedLock $locks, string $gate): void
    {
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
    }
}
