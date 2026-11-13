<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Queues\QueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\RateLimitClass;
use App\Http\Controllers\System\SpecificationPage;
use App\Http\Middleware\IdentifyCaller;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\ResolveCallerAddress;
use App\Jobs\System\PurgeLogEntries;
use App\Services\Audit\WorkingStore;
use App\Services\Queues\Facts\SystemFaults;
use App\Services\System\StoredLog;
use App\Support\Api\CursorPager;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\System\AttachStoredLog;
use App\Support\System\NamedConnectionResolver;
use App\Support\System\StoredLogHandler;
use App\Support\System\SystemSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The system part (docs/design.md OPS-4, OPS-9, API-9, LOG-4, LOG-6): what the organization calls
 * itself, the health address, the published specification and its page, and the stored log with its
 * daily purge.
 *
 * The stored log is one more destination of the configured log channel, added as a tap on it, so the
 * channel and where it writes stay as the environment says (LOG-7). It writes on a connection of its
 * own, a copy of the default one's configuration, so its lines are kept whether or not the request's
 * transaction commits.
 */
final class SystemServiceProvider extends ServiceProvider
{
    /** Where the specification's page is served. */
    public const string SPECIFICATION_PAGE = '/specification';

    /**
     * Add the stored log's connection and its tap on the configured channel, and bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $default = config('database.default');
        config(['database.connections.'.StoredLog::CONNECTION => config('database.connections.'.(is_string($default) ? $default : ''))]);
        $channel = config('logging.default');
        if (is_string($channel)) {
            $taps = config("logging.channels.{$channel}.tap");
            config(["logging.channels.{$channel}.tap" => [...(is_array($taps) ? $taps : []), AttachStoredLog::class]]);
        }

        $this->app->singleton(StoredLog::class, static fn (Application $app): StoredLog => new StoredLog(
            new WorkingStore(new NamedConnectionResolver($app->make(ConnectionResolverInterface::class), StoredLog::CONNECTION)),
            $app->make(WorkingStore::class),
            $app->make(CursorPager::class),
            $app->make(ClockInterface::class),
        ));
        $this->app->singleton(StoredLogHandler::class, static fn (Application $app): StoredLogHandler => new StoredLogHandler(
            static fn (): SettingsReader => $app->make(SettingsReader::class),
            static fn (): StoredLog => $app->make(StoredLog::class),
            $app->make(ClockInterface::class),
            static fn (): LoggerInterface => $app->make(LoggerInterface::class),
        ));
    }

    /**
     * Declare the settings and their checks, serve the specification's page, and schedule the purge of the
     * stored log.
     */
    public function boot(): void
    {
        $declarations = $this->app->make(SettingDeclarations::class);
        foreach (SystemSettings::declarations() as $declaration) {
            $declarations->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (SystemSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        // Outside the api group, so it is given the steps a public operation has before its work: who calls,
        // from where (a blocked address is refused), and the public reading rate limit.
        Route::get(self::SPECIFICATION_PAGE, SpecificationPage::class)->middleware([
            IdentifyCaller::class,
            ResolveCallerAddress::class,
            RateLimit::using(RateLimitClass::PublicReading),
        ]);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeLogEntries::class)->daily();
        });

        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::SystemFaults, 'System faults', [QueueKey::SystemFaults->startingRole()], fn (): QueueReader => $this->app->make(SystemFaults::class)));
    }
}
