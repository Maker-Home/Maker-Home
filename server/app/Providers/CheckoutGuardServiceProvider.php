<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\ActorContext;
use App\Contracts\PathRecordResource;
use App\Contracts\Payments\CheckoutGuard;
use App\Enums\SettingGroup;
use App\Jobs\CheckoutGuard\PurgeCheckoutAttemptCounts;
use App\Models\CheckoutGuard\CheckoutPause;
use App\Services\Audit\AuditRecordNames;
use App\Services\CheckoutGuard\CheckoutAttemptCounts;
use App\Services\CheckoutGuard\CheckoutChallenges;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Services\CheckoutGuard\CheckoutPauses;
use App\Services\CheckoutGuard\CheckoutStateResource;
use App\Services\CheckoutGuard\CountingCheckoutGuard;
use App\Support\Api\PathRecords;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * The checkout guard part (docs/design.md SEC-12, SEC-15, SEC-29, SEC-63): it fulfils the contract
 * {@see CheckoutGuard} with {@see CountingCheckoutGuard}, which replaces the default that pauses every
 * checkout, and declares the guard's settings. It schedules the purge of the counts the guard has done
 * with. The challenge a public checkout asks is the challenges part's ({@see ChallengesServiceProvider}).
 */
final class CheckoutGuardServiceProvider extends ServiceProvider
{
    /**
     * Bind the guard in the stub's place, and the pauses it keeps.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(CheckoutGuard::class, CountingCheckoutGuard::class);
        // The guard keeps the pauses for the life of a process, and a worker gets a new Context for each job.
        $this->app->singleton(CheckoutPauses::class, static fn (Application $app): CheckoutPauses => new CheckoutPauses(
            $app->make(ClockInterface::class),
            $app->make(ConnectionResolverInterface::class),
            $app->make(ActorContext::class),
            static fn (): ContextRepository => $app->make(ContextRepository::class),
        ));
        $this->app->singleton(CheckoutAttemptCounts::class);
        $this->app->singleton(CheckoutChallenges::class);
        $this->app->singleton(CheckoutConditions::class);
        $this->app->singleton(CountingCheckoutGuard::class);
        $this->app->singleton(CheckoutStateResource::class);
    }

    /**
     * Declare the settings and the purge, and answer how checkout stands
     * for the check of a pause's and a resume's `If-Match`.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A pause is named by why it was made.
        $recordNames->addNamedBy(CheckoutPause::class, AuditRecordNames::each(static fn (CheckoutPause $pause): string => $pause->reason));
        $this->app->make(PathRecords::class)->registerResource(CheckoutStateResource::NAME, fn (): PathRecordResource => $this->app->make(CheckoutStateResource::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (CheckoutGuardSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Financials);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(CheckoutGuardSettings::WINDOW_MINUTES, SettingChecks::between(1, 1440));
        $checks->add(CheckoutGuardSettings::SOURCE_DECLINES, SettingChecks::atLeast(1));
        $checks->add(CheckoutGuardSettings::SOURCE_STARTS, SettingChecks::atLeast(1));
        $checks->add(CheckoutGuardSettings::PAUSE_DECLINES, SettingChecks::atLeast(2));

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeCheckoutAttemptCounts::class)->hourly();
        });
    }
}
