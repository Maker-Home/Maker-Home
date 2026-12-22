<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\OneOff\PeopleThroughKeyCommand;
use App\Contracts\IntegrationKeys\KeySecretCheck;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\IntegrationKeys\ReadIntegrationKey;
use App\Http\Resources\IntegrationKeys\IntegrationKey as IntegrationKeyResource;
use App\Jobs\IntegrationKeys\AnnounceQuietKeys;
use App\Jobs\IntegrationKeys\PurgeKeyAddresses;
use App\Jobs\IntegrationKeys\RaiseUnusualKeyVolumes;
use App\Jobs\IntegrationKeys\SendKeySummaries;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\AuditReader;
use App\Services\Audit\AuditRecordNames;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\CallerKeyBehindFrontend;
use App\Services\IntegrationKeys\IntegrationKeyPathResolver;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\IntegrationKeys\KeyHealth;
use App\Services\IntegrationKeys\KeyResources;
use App\Services\IntegrationKeys\KeySummaries;
use App\Services\IntegrationKeys\KeyUnusualUses;
use App\Services\IntegrationKeys\KeyVolumes;
use App\Services\IntegrationKeys\QuietKeyAnnouncements;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\IntegrationKeys\ServerCertificate;
use App\Services\IntegrationKeys\StoredKeyPermissions;
use App\Services\IntegrationKeys\StoredKeyVerifier;
use App\Services\Tasks\Details\GoneQuiet;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\IntegrationKeys\HashedSecretCheck;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The integration keys part (docs/design.md API-17, API-22, PRM-12, INT-14): keys made for programs and
 * frontends, checked when presented, stamped when they call, and announced when they go quiet and when
 * they are heard from again.
 *
 * It binds the two contracts the API layer and the permission function stand on, the key verifier and
 * what a key holds, in place of their stand-ins; resolves the path parameter `integrationKeyId`;
 * registers and schedules its announcing job; declares its settings; and schedules, daily, the purge of
 * the addresses each key has called from and the alert on a volume far from a key's norm (SEC-28).
 */
final class IntegrationKeysServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's contracts and services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(KeySecretCheck::class, HashedSecretCheck::class);
        $this->app->singleton(KeyHealth::class);
        $this->app->singleton(KeyAddresses::class);
        $this->app->singleton(KeyColumns::class);
        $this->app->singleton(KeyVolumes::class);
        $this->app->singleton(IntegrationKeyService::class);
        $this->app->singleton(KeyGrantRules::class);
        $this->app->singleton(QuietKeyAnnouncements::class);
        $this->app->singleton(IntegrationKeyVerifier::class, StoredKeyVerifier::class);
        // Made at its first use, not when artisan lists its commands: a machine with no master key yet must
        // still list them and generate one.
        $this->app->when(PeopleThroughKeyCommand::class)->needs(IntegrationKeyService::class)->give(static fn (Application $app): IntegrationKeyService => (new \ReflectionClass(IntegrationKeyService::class))
            ->newLazyProxy(static fn (): IntegrationKeyService => $app->make(IntegrationKeyService::class)));
        $this->app->when(PeopleThroughKeyCommand::class)->needs(AuditReader::class)->give(static fn (Application $app): AuditReader => (new \ReflectionClass(AuditReader::class))
            ->newLazyProxy(static fn (): AuditReader => $app->make(AuditReader::class)));
        $this->app->singleton(KeyPermissions::class, StoredKeyPermissions::class);
        $this->app->singleton(ActedByCaller::class);
        $this->app->singleton(CallerKeyBehindFrontend::class);
        $this->app->singleton(HashedSecretCheck::class);
        $this->app->singleton(IntegrationKeyPathResolver::class);
        $this->app->singleton(KeyResources::class);
        $this->app->singleton(KeySummaries::class);
        $this->app->singleton(KeyUnusualUses::class);
        $this->app->singleton(ResponsiblePerson::class);
        $this->app->singleton(ServerCertificate::class);
        $this->app->singleton(StoredKeyPermissions::class);
        $this->app->singleton(StoredKeyVerifier::class);
    }

    /**
     * Declare the settings, resolve the part's path parameter and register the key's answer a write's If-Match
     * is compared with, register its job, and schedule the jobs.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(IntegrationKey::class);
        // A notice to the board names a key by what its admin called it, with its id beside it, and a key
        // that signs people in by the client it serves as well (D127).
        $this->app->make(RecordNames::class)->add('integrationKeyId', fn (string $id): ?string => $this->app->make(IntegrationKeyService::class)->shownName($id));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (IntegrationKeySettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(IntegrationKeySettings::ADDRESS_KEEP_DAYS, SettingChecks::atLeast(1));
        $checks->add(IntegrationKeySettings::VOLUME_HISTORY_DAYS, SettingChecks::atLeast(IntegrationKeySettings::LEAST_HISTORY_DAYS));
        $checks->add(IntegrationKeySettings::VOLUME_FACTOR, SettingChecks::atLeast(IntegrationKeySettings::LEAST_VOLUME_FACTOR));
        $checks->add(IntegrationKeySettings::BUILDING_NETWORK_RANGES, IntegrationKeySettings::buildingNetworkCheck(fn (): bool => $this->app->make(IntegrationKeyService::class)->anyWorkingKeyNamesBuildingNetwork()));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('integrationKeyId', fn (): PathRecordResolver => $this->app->make(IntegrationKeyPathResolver::class));
        $paths->registerResource('integrationKeyId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'integrationKeyId', IntegrationKey::class, ReadIntegrationKey::class, fn (IntegrationKey $key, Caller $caller): IntegrationKeyResource => $this->app->make(KeyResources::class)->one($key, $caller)));

        $this->app->make(SchedulableJobs::class)->register(AnnounceQuietKeys::class);
        $this->app->make(NotificationCatalogue::class)->declare(KeySummaries::notification());
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(AnnounceQuietKeys::class)->name(AnnounceQuietKeys::key())->daily();
            $schedule->job(PurgeKeyAddresses::class)->daily();
            $schedule->job(RaiseUnusualKeyVolumes::class)->daily();
            $schedule->job(SendKeySummaries::class)->hourly();
        });

        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::GoneQuiet, 'Gone quiet', [TaskListKey::GoneQuiet->startingRole()], fn (): TaskListReader => $this->app->make(GoneQuiet::class)));
    }
}
