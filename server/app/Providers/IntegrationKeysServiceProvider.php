<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\PathRecordResolver;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Jobs\IntegrationKeys\AnnounceQuietKeys;
use App\Services\IntegrationKeys\IntegrationKeyPathResolver;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\IntegrationKeys\KeyHealth;
use App\Services\IntegrationKeys\QuietKeyAnnouncements;
use App\Services\IntegrationKeys\StoredKeyPermissions;
use App\Services\IntegrationKeys\StoredKeyVerifier;
use App\Services\Queues\Facts\GoneQuiet;
use App\Support\Api\PathRecords;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The integration keys part (docs/design.md API-17, API-22, PRM-12, INT-14): keys made for programs and
 * frontends, checked when presented, stamped when they call, and announced when they go quiet and when
 * they are heard from again.
 *
 * It binds the two contracts the API layer and the permission function stand on, the key verifier and
 * what a key holds, in place of their stand-ins; resolves the path parameter `integrationKeyId`; and
 * registers and schedules its announcing job.
 */
final class IntegrationKeysServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's contracts and services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(KeyHealth::class);
        $this->app->singleton(KeyAddresses::class);
        $this->app->singleton(IntegrationKeyService::class);
        $this->app->singleton(KeyGrantRules::class);
        $this->app->singleton(QuietKeyAnnouncements::class);
        $this->app->singleton(IntegrationKeyVerifier::class, StoredKeyVerifier::class);
        $this->app->singleton(KeyPermissions::class, StoredKeyPermissions::class);
    }

    /**
     * Resolve the part's path parameter, register its job, and schedule it.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('integrationKeyId', fn (): PathRecordResolver => $this->app->make(IntegrationKeyPathResolver::class));

        $this->app->make(SchedulableJobs::class)->register(AnnounceQuietKeys::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(AnnounceQuietKeys::class)->name(AnnounceQuietKeys::key())->daily();
        });

        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::GoneQuiet, 'Gone quiet', [QueueKey::GoneQuiet->startingRole()], fn (): QueueReader => $this->app->make(GoneQuiet::class)));
    }
}
