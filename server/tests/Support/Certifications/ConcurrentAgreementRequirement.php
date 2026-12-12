<?php

declare(strict_types=1);

namespace Tests\Support\Certifications;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Requirements\RequirementType;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Certifications\CertificationRequirements;
use App\Services\Certifications\Certifications;
use App\Services\Documents\DocumentRepository;
use App\Services\Requirements\Requirements;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that, at the same moment as another, either retires an agreement or writes a
 * certification's list of requirements naming it, as the change of a certification writes it, for the test of
 * the two together: each boots the application afresh against the run's database, says `ready` on a line of its
 * own, waits at the gate, a session lock the test holds, then acts and prints `done` or the refusal's code.
 */
final class ConcurrentAgreementRequirement
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  `retire` or `require`.
     * @param  string  $agreementId  The public id of the agreement's document.
     * @param  string  $certificationId  The public id of the certification.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $act, string $agreementId, string $certificationId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($act, true).', '.var_export($agreementId, true).', '.var_export($certificationId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $act  `retire` or `require`.
     * @param  string  $agreementId  The public id of the agreement's document.
     * @param  string  $certificationId  The public id of the certification.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record is not there.
     */
    public static function run(string $act, string $agreementId, string $certificationId, string $gate): void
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
        $agreement = $app->make(AgreementDocuments::class)->find($agreementId) ?? throw new \RuntimeException('The agreement is not there.');

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $act === 'retire'
            ? $app->make(DocumentRepository::class)->retire($agreement, ActedBy::system(), null)
            : $app->make(ConnectionResolverInterface::class)->connection()->transaction(static function () use ($app, $agreementId, $certificationId): Refusal|string {
                $certification = $app->make(Certifications::class)->inUseForUpdate($certificationId) ?? throw new \RuntimeException('The certification is not there.');
                $checked = $app->make(Requirements::class)->checked([['type' => RequirementType::Agreement, 'documentId' => $agreementId, 'accepts' => null]]);
                if ($checked instanceof Refusal) {
                    return $checked;
                }
                $app->make(CertificationRequirements::class)->set($certification, $checked);

                return 'done';
            });
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'done');
    }
}
