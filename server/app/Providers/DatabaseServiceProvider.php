<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\DatabaseHostDisk;
use App\Contracts\DeferredStepScheduler;
use App\Contracts\NamedLock;
use App\Enums\SettingType;
use App\Listeners\Database\RecordDeferredSteps;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\DiskGuard;
use App\Services\Database\ForegroundStepScheduler;
use App\Services\Database\MigrationCatalogue;
use App\Services\Database\PostgresHostDisk;
use App\Services\Database\RecordedSteps;
use App\Support\Database\PostgresNamedLock;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The database part: database migrations with deferred steps (docs/design.md OPS-11, D162), the disk
 * guard, the named lock, and the `mh db` commands.
 *
 * The scheduler of deferred steps is bound only when no part has bound one: until the background-work
 * part binds its own, the steps run at once in the process that asked ({@see ForegroundStepScheduler}).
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
        $this->app->singleton(DatabaseHostDisk::class, PostgresHostDisk::class);
        $this->app->singletonIf(DeferredStepScheduler::class, ForegroundStepScheduler::class);
        $this->app->singleton(RecordedSteps::class);
        $this->app->singleton(DeferredStepStore::class);
        $this->app->singleton(DiskGuard::class);
        $this->app->singleton(RuntimeEnvironment::class, function (): RuntimeEnvironment {
            $environment = config('app.env');

            return new RuntimeEnvironment(is_string($environment) ? $environment : 'production');
        });
        $this->app->bind(MigrationCatalogue::class, function (): MigrationCatalogue {
            return new MigrationCatalogue($this->app->make('migrator'), $this->app->make(Filesystem::class), database_path('migrations'));
        });
    }

    /**
     * Declare the disk margin and listen for migrations that have applied.
     */
    public function boot(): void
    {
        $this->app->make(SettingDeclarations::class)->declare(new SettingDeclaration(
            DiskGuard::MARGIN_SETTING,
            SettingType::Integer,
            DiskGuard::DEFAULT_MARGIN_BYTES,
        ));
        Event::listen(MigrationEnded::class, RecordDeferredSteps::class);
    }
}
