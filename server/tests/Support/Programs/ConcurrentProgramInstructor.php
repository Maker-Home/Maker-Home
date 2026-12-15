<?php

declare(strict_types=1);

namespace Tests\Support\Programs;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that adds one person to a program's instructors at the same moment as others, for
 * the tests of additions sent together: several run together against the run's database, each booting the
 * application afresh, so their additions truly meet. Started as `php -r` with the run's environment, it
 * says `ready` on a line of its own and waits at the gate, a session lock the test holds; then adds the
 * person, as a part that asks no caller, and prints `added`, or the refusal's code.
 */
final class ConcurrentProgramInstructor
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $programId  The public id of the program.
     * @param  string  $personId  The public id of the person.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $programId, string $personId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($programId, true).', '.var_export($personId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and add.
     *
     * @param  string  $programId  The public id of the program.
     * @param  string  $personId  The public id of the person.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record is not there.
     */
    public static function run(string $programId, string $personId, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $person = $app->make(PersonRepository::class)->find($personId) ?? throw new \RuntimeException('The person is not there.');
        $program = $app->make(Programs::class)->record($programId) ?? throw new \RuntimeException('The program is not there.');
        $instructors = $app->make(ProgramInstructors::class);

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $added = $instructors->add(null, $program, $person);
        fwrite(STDOUT, $added instanceof Refusal ? $added->code->value : 'added');
    }
}
