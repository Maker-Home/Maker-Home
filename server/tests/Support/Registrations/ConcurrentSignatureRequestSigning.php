<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementSigner;
use App\Models\People\Person;
use App\Models\Registrations\SignatureRequest;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\SignatureRequests;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that signs the waiver through a signature request at the same moment as another,
 * as two phones with one code do, for the tests of things sent together. Its clock stands at a moment the
 * test gives, the day of the check-in's meeting. Started as `php -r` with the run's environment; once booted it says `ready` and waits at the gate, a session lock the test holds,
 * then signs and prints `signed`, or the refusal's code. Given whose part it signs, it then checks in what
 * waited for the person, as the listener does once the signature commits.
 */
final class ConcurrentSignatureRequestSigning
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $requestId  The public id of the request.
     * @param  string  $waiverKey  The key of the agreement the test names as the waiver.
     * @param  int  $versionNumber  The version signed.
     * @param  string  $at  The moment its clock stands at, `U.u`.
     * @param  string  $gate  The session lock to wait at.
     * @param  ?AgreementSigner  $signer  Whose part it signs; none said when null.
     */
    public static function command(string $requestId, string $waiverKey, int $versionNumber, string $at, string $gate, ?AgreementSigner $signer = null): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', [var_export($requestId, true), var_export($waiverKey, true), (string) $versionNumber, var_export($at, true), var_export($gate, true), var_export($signer === null ? '' : $signer->value, true)]).');';
    }

    /**
     * Boot the application, wait at the gate and sign.
     *
     * @param  string  $requestId  The request's public id.
     * @param  string  $waiverKey  The key of the waiver.
     * @param  int  $versionNumber  The version signed.
     * @param  string  $at  The moment its clock stands at, `U.u`.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $signer  Whose part it signs; empty where none is said.
     *
     * @throws \RuntimeException When the gate did not open within a minute, the moment is not one, or the id names nothing.
     */
    public static function run(string $requestId, string $waiverKey, int $versionNumber, string $at, string $gate, string $signer = ''): void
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
        $request = (new SignatureRequest)->newQuery()->where('public_id', $requestId)->first() ?? throw new \RuntimeException('No such request.');
        $requests = $app->make(SignatureRequests::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $part = $signer === '' ? null : AgreementSigner::from($signer);
        $answer = $requests->sign($request, $waiverKey, $versionNumber, 'Sample Signer', $part);
        if (! $answer instanceof Refusal && $part !== null) {
            $app->make(CheckIns::class)->followSignature((new Person)->newQuery()->whereKey($request->person_id)->firstOrFail());
        }
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'signed');
    }
}
