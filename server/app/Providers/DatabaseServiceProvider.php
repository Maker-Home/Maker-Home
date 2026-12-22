<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\DatabaseHostDisk;
use App\Contracts\DeferredStepScheduler;
use App\Contracts\NamedLock;
use App\Enums\EnvironmentName;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Listeners\Database\InstallDiskProbe;
use App\Listeners\Database\RecordDeferredSteps;
use App\Services\Database\CommitBeforeCallOut;
use App\Services\Database\DeferredStepRunner;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\DiskGuard;
use App\Services\Database\DiskProbeInstaller;
use App\Services\Database\ForegroundStepScheduler;
use App\Services\Database\MigrationCatalogue;
use App\Services\Database\MigrationRecord;
use App\Services\Database\MigrationStatus;
use App\Services\Database\PostgresHostDisk;
use App\Services\Database\RecordedSteps;
use App\Support\Database\BulkEnd;
use App\Support\Database\DatabaseFailure;
use App\Support\Database\PostgresNamedLock;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Database\TransactionTry;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\System\AlertHandler;
use App\Support\System\ShutdownSteps;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\SchemaLoaded;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The database part: database migrations with deferred steps (docs/design.md OPS-11, D162), the disk
 * guard, the named lock, the try of an API write that is open now, and the `mh db` commands.
 *
 * Laravel's record of migrations is {@see MigrationRecord}, which keeps when each one applied. The
 * scheduler of deferred steps is bound only when no part has bound one; this part's own runs the
 * steps at once in the process that asked ({@see ForegroundStepScheduler}). Laravel's commands that
 * roll migrations back or wipe the database are refused: migrations go forward only.
 */
final class DatabaseServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(NamedLock::class, PostgresNamedLock::class);
        $this->app->scoped(TransactionTry::class);
        $this->app->singleton(DatabaseHostDisk::class, PostgresHostDisk::class);
        $this->app->singletonIf(DeferredStepScheduler::class, ForegroundStepScheduler::class);
        $this->app->singleton(RecordedSteps::class);
        $this->app->singleton(DeferredStepStore::class);
        $this->app->singleton(DiskGuard::class);
        $this->app->singleton(RuntimeEnvironment::class, function (): RuntimeEnvironment {
            $environment = config('app.env');
            $variable = config('app.environment_variable');

            return new RuntimeEnvironment(EnvironmentName::fromVariable(is_string($environment) ? $environment : null), is_string($variable) ? $variable : null);
        });
        $this->app->singleton(MigrationCatalogue::class, function (): MigrationCatalogue {
            return new MigrationCatalogue($this->app->make('migrator'), $this->app->make(Filesystem::class), database_path('migrations'));
        });
        // Laravel's record of migrations, which its migrator writes, keeps the moment each one applied.
        $this->app->extend('migration.repository', function (): MigrationRecord {
            $table = config('database.migrations.table');

            return new MigrationRecord($this->app->make(ConnectionResolverInterface::class), is_string($table) ? $table : 'migrations', $this->app->make(ClockInterface::class));
        });
        $this->app->singleton(MigrationRecord::class, function (): MigrationRecord {
            return $this->app->make('migration.repository');
        });
        $this->app->singleton(BulkEnd::class);
        $this->app->singleton(CommitBeforeCallOut::class);
        $this->app->singleton(DeferredStepRunner::class);
        $this->app->singleton(DiskProbeInstaller::class);
        $this->app->singleton(ForegroundStepScheduler::class);
        $this->app->singleton(PostgresHostDisk::class);
        $this->app->singleton(PostgresNamedLock::class);
        $this->app->singleton(MigrationStatus::class);
    }

    /**
     * Declare the disk margin, listen for migrations that have applied and base files loaded, and report a
     * failed database statement as {@see DatabaseFailure} describes it: the driver's message can carry a
     * row's values, and Laravel's own report would log it whole (LOG-3). That holds for a driver's
     * failure thrown bare (a deferred constraint failing at commit) and for one inside another exception,
     * whose previous messages Laravel's report also writes whole: the outer class is logged, and the
     * driver's failure as described. Any other exception is left to Laravel's own report. A connection
     * kept open between requests (config/database.php) is handed on clean: at the end of every request a
     * transaction left open on it is rolled back. A request stopped out of memory reaches neither that nor
     * its own `finally`, so where the end of the request did not run, a step of the process's end
     * ({@see ShutdownSteps}) rolls back each connection opened and resets its session with `DISCARD ALL`,
     * PostgreSQL's reset for a pooled session: its locks, its session settings, its temporary tables and
     * its prepared statements (https://www.postgresql.org/docs/current/sql-discard.html). The server
     * options are the session's startup defaults and stand, and Laravel sets the time zone and the search
     * path again at the next request's connect. It cannot run inside a transaction, so it follows the
     * rollback.
     */
    public function boot(): void
    {
        $this->app->make(SettingDeclarations::class)->declare(new SettingDeclaration(
            DiskGuard::MARGIN_SETTING,
            SettingType::Integer,
            DiskGuard::DEFAULT_MARGIN_BYTES,
        ), SettingGroup::SysSettings);
        $this->app->make(SettingChecks::class)->add(DiskGuard::MARGIN_SETTING, SettingChecks::atLeast(0));
        DB::prohibitDestructiveCommands();
        Event::listen(MigrationEnded::class, RecordDeferredSteps::class);
        Event::listen(SchemaLoaded::class, InstallDiskProbe::class);
        // Only a connection kept between requests: a test that runs a request inside a transaction of its
        // own, to roll it back, keeps it open.
        $ended = new \ArrayObject(['done' => false]);
        $this->app->terminating(function () use ($ended): void {
            $ended['done'] = true;
            foreach ($this->app->make(DatabaseManager::class)->getConnections() as $connection) {
                $options = $connection->getConfig('options');
                if (is_array($options) && ($options[\PDO::ATTR_PERSISTENT] ?? false) !== false && $connection->transactionLevel() > 0) {
                    $connection->rollBack(0);
                }
            }
        });
        if (PHP_SAPI === 'fpm-fcgi') {
            // Only a connection a statement ran on is reset: none is opened to be reset.
            /** @var \ArrayObject<string, true> $opened The names of the connections a statement ran on. */
            $opened = new \ArrayObject([]);
            Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use ($opened): void {
                $opened[$query->connectionName] = true;
            });
            $this->app->make(ShutdownSteps::class)->add(function () use ($ended, $opened): void {
                if ($ended['done'] === true) {
                    return;
                }
                foreach ($this->app->make(DatabaseManager::class)->getConnections() as $name => $connection) {
                    if (! isset($opened[$name])) {
                        continue;
                    }
                    if ($connection->transactionLevel() > 0) {
                        $connection->rollBack(0);
                    }
                    $connection->statement('DISCARD ALL');
                }
            });
        }

        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $failure): ?false {
            $database = $failure;
            while ($database !== null && ! $database instanceof \PDOException) {
                $database = $database->getPrevious();
            }
            if ($database === null) {
                return null;
            }
            $context = ['failure' => DatabaseFailure::describe($database)];
            if ($database !== $failure) {
                $context = ['thrown' => $failure::class, ...$context];
            }
            $code = rtrim($this->app->basePath('app'), '/').'/';
            $where = array_find($failure->getTrace(), static fn (array $frame): bool => str_starts_with($frame['file'] ?? '', $code));
            $this->app->make(LoggerInterface::class)->error('A database statement failed', [
                ...$context,
                // The first frame in the project's own code, so two failed statements are two alerts.
                AlertHandler::ABOUT => $where === null ? '' : 'app/'.substr($where['file'], strlen($code)).':'.($where['line'] ?? 0),
                'at' => array_map(
                    static fn (array $frame): string => ($frame['file'] ?? '-').':'.($frame['line'] ?? 0).' '.($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'],
                    $failure->getTrace(),
                ),
            ]);

            return false;
        });
    }
}
