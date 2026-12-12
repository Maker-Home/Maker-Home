<?php

declare(strict_types=1);

namespace Tests\Support\AppData;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Services\AppData\AppDataService;
use App\Services\SignIn\ClientService;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that makes one change of what an app keeps about a person, for the tests of
 * changes sent together: several run together against the run's database, each booting the application
 * afresh, so their changes truly meet. Started as `php -r` with the run's environment; once booted, and
 * once it has read the person and the app it names, it says `ready` on a line of its own and waits at the
 * gate, a session lock the test holds, then acts and prints what it did. Its act is a change, which
 * sets one property to true and prints `changed`, or the refusal's code; or the app's removal, which
 * prints `removed`.
 */
final class ConcurrentAppDataChange
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $clientId  The app's public id.
     * @param  string  $property  The property it sets, or `remove` to remove the app.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $personId, string $clientId, string $property, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$personId, $clientId, $property, $gate])).');';
    }

    /**
     * Boot the application, read the person and the app, wait at the gate and act.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $clientId  The app's public id.
     * @param  string  $property  The property it sets, or `remove` to remove the app.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the person or the app is not there.
     */
    public static function run(string $personId, string $clientId, string $property, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $person = (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('No such person.');
        $client = (new Client)->newQuery()->where('public_id', $clientId)->first() ?? throw new \RuntimeException('No such app.');
        $appData = $app->make(AppDataService::class);

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        if ($property === 'remove') {
            $app->make(ClientService::class)->remove($client);
            fwrite(STDOUT, 'removed');

            return;
        }
        $changed = $appData->change($person, $client, (object) [$property => true]);
        fwrite(STDOUT, $changed instanceof Refusal ? $changed->code->value : 'changed');
    }
}
