<?php

declare(strict_types=1);

namespace Tests\Support\InstructorApplications;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Services\InstructorApplications\InstructorApplications;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which a member applies to teach a program at the same moment as another, for the
 * tests of things sent together. Started as `php -r` with the run's environment; once booted it says
 * `ready` on a line of its own and waits at the gate, a session lock the test holds, then applies and
 * prints `made`, or the refusal's code. An exception is left to end the process with its message, which
 * the test reads as a failure.
 */
final class ConcurrentApplication
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $personId  The public id of the member who applies.
     * @param  string  $programId  The program applied for.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $personId, string $programId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$personId, $programId, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and apply, as a member.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $programId  The program's public id.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the id names nobody.
     */
    public static function run(string $personId, string $programId, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $person = $app->make(PersonRepository::class)->find($personId) ?? throw new \RuntimeException('No such person.');
        $applications = $app->make(InstructorApplications::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $applications->apply($person, $programId, 'I can teach it.', null);
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'made');
    }
}
