<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\CallerAddress;
use App\Contracts\PathRecordResolver;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Contracts\RateLimits\TargetLimit;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Jobs\RateLimits\PurgeSecurityEvents;
use App\Models\RateLimits\BlockedAddress;
use App\Services\Audit\AuditRecordNames;
use App\Services\RateLimits\AfterTransactions;
use App\Services\RateLimits\BlockedAddresses;
use App\Services\RateLimits\BlockedAddressPathResolver;
use App\Services\RateLimits\BlockedRangesMemo;
use App\Services\RateLimits\RateLimitCounts;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEventPathResolver;
use App\Services\RateLimits\SecurityEvents;
use App\Services\RateLimits\SourceLimiter;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Support\Api\PathRecords;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The rate limits part (docs/design.md SEC-7, SEC-28, SEC-54, SEC-55, SEC-63): the one caller-address
 * function, a named limiter for every rate limit class with its failure limit, the blocked
 * addresses, the security events with their daily purge and the task list a person reads them in, and the
 * settings that give every number.
 */
final class RateLimitsServiceProvider extends ServiceProvider
{
    /**
     * Bind the caller-address function, the failure limit, the limit by
     * target, the count of what is made and the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(BlockedRangesMemo::class);
        $this->app->singleton(BlockedAddresses::class);
        $this->app->singleton(SecurityEvents::class);
        $this->app->singleton(SourceLimiter::class);
        $this->app->singleton(TargetLimit::class, SourceLimiter::class);
        $this->app->singleton(MadeLimit::class, SourceLimiter::class);
        $this->app->singleton(FailureLimit::class, SourceLimiter::class);
        $this->app->singleton(RefusedPermissions::class, SecurityEvents::class);
        $this->app->singleton(CallerAddress::class, TrustedCallerAddress::class);
        $this->app->singleton(AfterTransactions::class);
        $this->app->singleton(BlockedAddressPathResolver::class);
        $this->app->singleton(RateLimitCounts::class);
        $this->app->singleton(SecurityAlerts::class);
        $this->app->singleton(SecurityEventPathResolver::class);
        $this->app->singleton(TrustedCallerAddress::class);
    }

    /**
     * Declare the settings, each whole number with a floor of 1, each class's failures from 1 to
     * {@see RateLimitSettings::MOST_FAILURES_PER_MINUTE} and each type's count with the bounds that keep it alerting and the front's scheme header a header's name, resolve `blockedAddressId`, give every
     * class its limiter, schedule the purge of the security events, declare their task list, and forget the blocks read at the end of
     * every request and job and whenever a block changes or a transaction is rolled back.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A block is named by the range it blocks.
        $recordNames->addNamedBy(BlockedAddress::class, AuditRecordNames::each(static fn (BlockedAddress $address): string => $address->range));
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        $own = [];
        foreach (SecurityEventType::cases() as $type) {
            $own[RateLimitSettings::alertAt($type)] = RateLimitSettings::alertAtCheck($type);
        }
        foreach (RateLimitClass::cases() as $class) {
            $own[RateLimitSettings::failuresPerMinute($class)] = RateLimitSettings::failuresPerMinuteCheck();
        }
        foreach (RateLimitSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
            if ($declaration->type === SettingType::Integer) {
                $checks->add($declaration->name, $own[$declaration->name] ?? SettingChecks::atLeast(1));
            }
        }
        $checks->add(RateLimitSettings::FRONT_SCHEME_HEADER, RateLimitSettings::frontSchemeHeaderCheck());

        $this->app->make(PathRecords::class)->register('blockedAddressId', fn (): PathRecordResolver => $this->app->make(BlockedAddressPathResolver::class));
        $this->app->make(PathRecords::class)->register('securityEventId', fn (): PathRecordResolver => $this->app->make(SecurityEventPathResolver::class));

        foreach (RateLimitClass::cases() as $class) {
            RateLimiter::for($class->value, fn (Request $request): RefusalResponse|Unlimited => $this->app->make(SourceLimiter::class)->limit($class, $request));
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeSecurityEvents::class)->daily();
        });

        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::SecurityEvents, 'Security events', [TaskListKey::SecurityEvents->startingRole()], fn (): TaskListReader => $this->app->make(SecurityAlerts::class), resolvable: true));

        $blocks = $this->app->make(BlockedRangesMemo::class);
        $forgetBlocks = static function () use ($blocks): void {
            $blocks->forget();
        };
        Event::listen([
            'eloquent.saved: '.BlockedAddress::class, 'eloquent.deleted: '.BlockedAddress::class,
            TransactionRolledBack::class, JobAttempted::class,
        ], $forgetBlocks);
        $this->app->terminating($forgetBlocks);
    }
}
