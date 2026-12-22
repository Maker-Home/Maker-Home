<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Authorizer;
use App\Contracts\CallerAddress;
use App\Contracts\CallerIdentifier;
use App\Contracts\HookAnnouncer;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\Permissions\FieldsShownByRole;
use App\Contracts\Permissions\PathPersonIds;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\RateLimits\TargetLimit;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\RequestTimeLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\LimitRequestSize;
use App\Http\Middleware\LimitRequestTime;
use App\Jobs\Api\PurgeIdempotencyKeys;
use App\Services\Api\IdempotencyKeyStore;
use App\Services\Api\IdempotentResponseSecrets;
use App\Services\Api\ResponseAuthorizationsColumn;
use App\Services\Contract\ContractFiles;
use App\Services\Permissions\MentionPhotos;
use App\Support\Api\ApiControllerDispatcher;
use App\Support\Api\ApiRouteFiles;
use App\Support\Api\ConnectionOnlyCallerAddress;
use App\Support\Api\CursorPager;
use App\Support\Api\ExceptionResponses;
use App\Support\Api\IfMatchCheck;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\Api\MergedPager;
use App\Support\Api\NoFailureLimit;
use App\Support\Api\NoFieldsShownByRole;
use App\Support\Api\NoIntegrationKeys;
use App\Support\Api\NoMadeLimit;
use App\Support\Api\NoPathPersonIds;
use App\Support\Api\NoReauthentications;
use App\Support\Api\NoRequestTimeLimit;
use App\Support\Api\NoTargetLimit;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Api\PhpRequestTimeLimit;
use App\Support\Api\ReadPermission;
use App\Support\Api\RecordTag;
use App\Support\Api\RefusingAuthorizer;
use App\Support\Api\RefusingHookAnnouncer;
use App\Support\Api\RequestMemo;
use App\Support\Api\ResourceFieldCatalogue;
use App\Support\Api\ResponseWriter;
use App\Support\Api\SectionPager;
use App\Support\Api\StatementTally;
use App\Support\Api\VisibleClasses;
use App\Support\Contract\OutgoingWebhooks;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The API layer (docs/design.md section 5.2, SEC-47): the steps every request passes through, the
 * answer writer with its compiled catalogue of fields, which `mh catalogues cache` builds as Laravel's
 * `optimize` builds its own caches, the declarations of operations, the path resolvers, the pager and the idempotency keys,
 * whose kept answers are a store `mh oneoff reencrypt-secrets` encrypts again (SEC-64) and are purged
 * daily once no repeat is answered from them.
 *
 * The contracts the layer stands on belong to later parts, and each is bound here only when no part has
 * bound it already, to a stand-in that refuses or answers plainly: no person's token and no key is
 * known, nobody holds a permission and no field of a person is shown, the address is the connection's,
 * no reauthentication has been given, a hook cannot be announced, and neither a refused credential, a failure nor a target is counted. A part binds its own with `singleton`
 * in its own service provider. So does a named limiter: each rate limit class counts nothing until the
 * rate limits part defines it.
 */
final class ApiServiceProvider extends ServiceProvider
{
    /**
     * Bind the layer's services, and the stubs for the contracts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(OperationDeclarations::class);
        $this->app->singleton(PathRecords::class);
        $this->app->singleton(VisibleClasses::class);
        $this->app->singleton(StatementTally::class);
        // Bound, so the answer writer is given it: the picture beside each person an answer mentions.
        $this->app->singleton(MentionPhotos::class);
        $this->app->singleton(RequestMemo::class);
        $this->app->singleton(ResponseWriter::class);
        // Read from the compiled file in production, and from the code anywhere else.
        $this->app->singleton(ResourceFieldCatalogue::class, static fn (Application $app): ResourceFieldCatalogue => ResourceFieldCatalogue::load($app->make(RuntimeEnvironment::class), ResourceFieldCatalogue::fileOf($app)));
        $this->app->singleton(RecordTag::class, static fn (Application $app): RecordTag => RecordTag::fromMap($app->make(ContractFiles::class)->recordResourcesPath(), $app->make(OutgoingWebhooks::class)));
        $this->app->singleton(ExceptionResponses::class);
        $this->app->singleton(CursorPager::class);
        $this->app->singleton(IdempotencyKeyStore::class);
        $this->app->singleton(ResponseAuthorizationsColumn::class);
        $this->app->singleton(ControllerDispatcher::class, ApiControllerDispatcher::class);
        $this->app->singleton(RequestTimeLimit::class, $this->app->runningInConsole() ? NoRequestTimeLimit::class : PhpRequestTimeLimit::class);

        $this->app->singletonIf(IntegrationKeyVerifier::class, NoIntegrationKeys::class);
        $this->app->singletonIf(CallerIdentifier::class, KeyOnlyCallerIdentifier::class);
        $this->app->singletonIf(Authorizer::class, RefusingAuthorizer::class);
        $this->app->singletonIf(FieldsShownByRole::class, NoFieldsShownByRole::class);
        $this->app->singletonIf(PathPersonIds::class, NoPathPersonIds::class);
        $this->app->singletonIf(CallerAddress::class, ConnectionOnlyCallerAddress::class);
        $this->app->singletonIf(ReauthenticationVerifier::class, NoReauthentications::class);
        $this->app->singletonIf(HookAnnouncer::class, RefusingHookAnnouncer::class);
        $this->app->singletonIf(TargetLimit::class, NoTargetLimit::class);
        $this->app->singletonIf(MadeLimit::class, NoMadeLimit::class);
        $this->app->singletonIf(FailureLimit::class, NoFailureLimit::class);
        $this->app->singleton(ApiRouteFiles::class);
        $this->app->singleton(ConnectionOnlyCallerAddress::class);
        $this->app->singleton(IdempotentResponseSecrets::class);
        $this->app->singleton(IfMatchCheck::class);
        $this->app->singleton(KeyOnlyCallerIdentifier::class);
        $this->app->singleton(MergedPager::class);
        $this->app->singleton(NoFailureLimit::class);
        $this->app->singleton(NoFieldsShownByRole::class);
        $this->app->singleton(NoIntegrationKeys::class);
        $this->app->singleton(NoMadeLimit::class);
        $this->app->singleton(NoPathPersonIds::class);
        $this->app->singleton(NoReauthentications::class);
        $this->app->singleton(NoRequestTimeLimit::class);
        $this->app->singleton(NoTargetLimit::class);
        $this->app->singleton(PhpRequestTimeLimit::class);
        $this->app->singleton(RefusingHookAnnouncer::class);
        $this->app->singleton(RefusingAuthorizer::class);
        $this->app->singleton(SectionPager::class);
        $this->app->singleton(CheckScope::class);
        $this->app->singleton(ReadPermission::class);
    }

    /**
     * Declare the layer's settings and their floors, refuse undeclared input in every form request, give each rate
     * limit class a limiter until the rate limits part defines its own, register the kept answers as a
     * re-encryptable store, schedule their daily purge, and empty the request's memo whenever a record is
     * written, since every record is written by saving or deleting its model (AUD-1), and whenever a
     * transaction is rolled back, since what was read inside it may not stand, but for one that only read
     * and says so ({@see RequestMemo::rollBackReads()}). Every statement run, on any connection, is counted
     * for the answer's `Server-Timing` header. The compiled catalogue's two commands are Laravel's `optimize`
     * and `optimize:clear` steps for this layer.
     */
    public function boot(): void
    {
        $memo = $this->app->make(RequestMemo::class);
        $events = $this->app->make(Dispatcher::class);
        $tally = $this->app->make(StatementTally::class);
        $events->listen(QueryExecuted::class, static function (QueryExecuted $query) use ($tally): void {
            $tally->add($query->time ?? 0.0);
        });
        $events->listen(['eloquent.saved: *', 'eloquent.deleted: *'], static function () use ($memo): void {
            $memo->forget();
        });
        $events->listen(TransactionRolledBack::class, static function () use ($memo): void {
            $memo->rolledBack();
        });
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeIdempotencyKeys::class)->daily();
        });

        // Once every part has booted, so the settings' own store stays the first the command walks.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('idempotentAnswers', fn (): IdempotentResponseSecrets => $this->app->make(IdempotentResponseSecrets::class));
        });

        $settings = $this->app->make(SettingDeclarations::class);
        $settings->declare(new SettingDeclaration(LimitRequestSize::SETTING, SettingType::Integer, LimitRequestSize::DEFAULT_BYTES), SettingGroup::SysSettings);
        $settings->declare(new SettingDeclaration(LimitRequestTime::SETTING, SettingType::Integer, LimitRequestTime::DEFAULT_SECONDS), SettingGroup::SysSettings);
        $settings->declare(new SettingDeclaration(IdempotencyKeyStore::HOURS_SETTING, SettingType::Integer, IdempotencyKeyStore::DEFAULT_HOURS), SettingGroup::SysSettings);
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(LimitRequestSize::SETTING, SettingChecks::atLeast(1024));
        $checks->add(LimitRequestTime::SETTING, SettingChecks::between(1, LimitRequestTime::GREATEST_SECONDS));
        $checks->add(IdempotencyKeyStore::HOURS_SETTING, SettingChecks::atLeast(1));

        FormRequest::failOnUnknownFields();

        $this->optimizes(optimize: 'mh:catalogues:cache', clear: 'mh:catalogues:clear', key: 'catalogues');

        foreach (RateLimitClass::cases() as $class) {
            if (RateLimiter::limiter($class->value) === null) {
                RateLimiter::for($class->value, static fn (): Limit => Limit::none());
            }
        }
    }
}
