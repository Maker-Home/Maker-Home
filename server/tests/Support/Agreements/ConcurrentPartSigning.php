<?php

declare(strict_types=1);

namespace Tests\Support\Agreements;

use App\Contracts\ActorContext;
use App\Contracts\Agreements\Agreements;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Agreements\Agreement;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Registrations\CheckIns;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that signs one part of the waiver for a person under 18 at the same moment as
 * another process signs the other part, the child's own or a guardian's, for the tests of things sent
 * together. Its clock stands at a moment the test gives. Started as `php -r` with the run's environment;
 * once booted it says `ready` and waits at the gate, a session lock the test holds, then records the
 * signature, and once that commits checks in what waited for it, as the listener on the signature's hook
 * does, and prints how many it checked in, or the refusal's code.
 */
final class ConcurrentPartSigning
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $personId  The public id of the person signed for.
     * @param  ?string  $guardianId  The public id of the guardian on record who signs; null where the person signs.
     * @param  string  $waiverKey  The key of the agreement the test names as the waiver.
     * @param  string  $at  The moment its clock stands at, `U.u`.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $personId, ?string $guardianId, string $waiverKey, string $at, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', [var_export($personId, true), var_export($guardianId ?? '', true), var_export($waiverKey, true), var_export($at, true), var_export($gate, true)]).');';
    }

    /**
     * Boot the application, wait at the gate, sign and check in.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $guardianId  The guardian's public id; empty where the person signs.
     * @param  string  $waiverKey  The key of the waiver.
     * @param  string  $at  The moment its clock stands at, `U.u`.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, the moment is not one, or an id names nothing.
     */
    public static function run(string $personId, string $guardianId, string $waiverKey, string $at, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[RegistrationSettings::WAIVER_AGREEMENT] = $waiverKey;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $moment = CarbonImmutable::createFromFormat('U.u', $at) ?: throw new \RuntimeException('Not a moment.');
        CarbonImmutable::setTestNow($moment);
        Carbon::setTestNow($moment);
        $person = (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('No such person.');
        $guardian = $guardianId === '' ? null : ((new Person)->newQuery()->where('public_id', $guardianId)->first() ?? throw new \RuntimeException('No such guardian.'));
        $waiver = (new Agreement)->newQuery()->where('key', $waiverKey)->first() ?? throw new \RuntimeException('No such agreement.');
        $version = $app->make(AgreementBook::class)->currentVersions([$waiver])[$waiver->id];
        $agreements = $app->make(Agreements::class);
        $database = $app->make(ConnectionInterface::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $signed = $database->transaction(static fn (): object => $agreements->record(new SignatureToRecord($version, $person, 'Sample Signer', AgreementSigningPlace::Portal, $guardian)));
        if ($signed instanceof Refusal) {
            fwrite(STDOUT, $signed->code->value);

            return;
        }
        fwrite(STDOUT, (string) $app->make(CheckIns::class)->followSignature($person));
    }
}
