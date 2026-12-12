<?php

declare(strict_types=1);

namespace Tests\Support\Certifications;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\Certifications\GrantMethod;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that grants a certification by hand, in a person's name, while a test changes what
 * the certification carries in a transaction of its own: as an operation does, it reads the certification
 * first, without a lock, then says `ready` on a line of its own and waits at the gate, a session lock the
 * test holds; then grants it in one transaction and prints the public id of the holding it was answered
 * with, or the refusal's code.
 */
final class GrantWhileSetting
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $personId  The public id of the person granted it.
     * @param  string  $granterId  The public id of the person who grants it.
     * @param  string  $certificationId  The public id of the certification.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $personId, string $granterId, string $certificationId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($personId, true).', '.var_export($granterId, true).', '.var_export($certificationId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, read the certification, wait at the gate and grant.
     *
     * @param  string  $personId  The public id of the person granted it.
     * @param  string  $granterId  The public id of the person who grants it.
     * @param  string  $certificationId  The public id of the certification.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record is not there.
     */
    public static function run(string $personId, string $granterId, string $certificationId, string $gate): void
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
        $people = $app->make(PersonRepository::class);
        $person = $people->find($personId) ?? throw new \RuntimeException('The person is not there.');
        $granter = $people->find($granterId) ?? throw new \RuntimeException('The granter is not there.');
        $certification = $app->make(Certifications::class)->record($certificationId) ?? throw new \RuntimeException('The certification is not there.');
        $holdings = $app->make(CertificationHoldings::class);

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $answer = $app->make(ConnectionInterface::class)->transaction(static function () use ($holdings, $person, $granter, $certification): string {
            $holding = $holdings->grant($person, $certification, GrantMethod::Hand, ActedBy::person($granter), 'Granted while it was being set.');

            return $holding instanceof Refusal ? $holding->code->value : $holding->public_id;
        });
        fwrite(STDOUT, $answer);
    }
}
