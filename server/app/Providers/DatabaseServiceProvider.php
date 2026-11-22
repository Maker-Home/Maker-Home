<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\DatabaseHostDisk;
use App\Contracts\DeferredStepScheduler;
use App\Contracts\NamedLock;
use App\Enums\EnvironmentName;
use App\Enums\SettingType;
use App\Listeners\Database\InstallDiskProbe;
use App\Listeners\Database\RecordDeferredSteps;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\DiskGuard;
use App\Services\Database\ForegroundStepScheduler;
use App\Services\Database\MigrationCatalogue;
use App\Services\Database\MigrationRecord;
use App\Services\Database\PostgresHostDisk;
use App\Services\Database\RecordedSteps;
use App\Support\Database\DatabaseFailure;
use App\Support\Database\PostgresNamedLock;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Database\TransactionTry;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\System\AlertHandler;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\MigrationEnded;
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
        $this->app->bind(MigrationCatalogue::class, function (): MigrationCatalogue {
            return new MigrationCatalogue($this->app->make('migrator'), $this->app->make(Filesystem::class), database_path('migrations'));
        });
        // Laravel's record of migrations, which its migrator writes, keeps the moment each one applied.
        $this->app->extend('migration.repository', function (): MigrationRecord {
            $table = config('database.migrations.table');

            return new MigrationRecord($this->app->make(ConnectionResolverInterface::class), is_string($table) ? $table : 'migrations', $this->app->make(ClockInterface::class));
        });
        $this->app->bind(MigrationRecord::class, function (): MigrationRecord {
            return $this->app->make('migration.repository');
        });
    }

    /**
     * Declare the disk margin, listen for migrations that have applied and base files loaded, and report a
     * failed database statement as {@see DatabaseFailure} describes it: the driver's message can carry a
     * row's values, and Laravel's own report would log it whole (LOG-3). That holds for a driver's
     * failure thrown bare (a deferred constraint failing at commit) and for one inside another exception,
     * whose previous messages Laravel's report also writes whole: the outer class is logged, and the
     * driver's failure as described. Any other exception is left to Laravel's own report.
     */
    public function boot(): void
    {
        $this->app->make(SettingDeclarations::class)->declare(new SettingDeclaration(
            DiskGuard::MARGIN_SETTING,
            SettingType::Integer,
            DiskGuard::DEFAULT_MARGIN_BYTES,
        ));
        $this->app->make(SettingChecks::class)->add(DiskGuard::MARGIN_SETTING, SettingChecks::atLeast(0));
        DB::prohibitDestructiveCommands();
        Event::listen(MigrationEnded::class, RecordDeferredSteps::class);
        Event::listen(SchemaLoaded::class, InstallDiskProbe::class);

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
