<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\ActorContext;
use App\Services\Audit\AuditChainWriter;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\AuditFingerprinter;
use App\Services\Audit\AuditPath;
use App\Services\Audit\CurrentActorContext;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\StatementClassifier;
use App\Services\Audit\WriteGuard;
use App\Support\Audit\RecordServices;
use App\Support\PublicIdGenerator;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The audit part: the one path a record is written by, the guard that makes it the only one, the actor
 * context, the working store and the trail's reader and verifier (docs/design.md AUD-1, AUD-6, AUD-9,
 * D154).
 *
 * Every PostgreSQL connection the application makes is an {@see AuditedConnection}, each with its own
 * {@see WriteGuard}; the record services it hands to models are made at their first use. The migration
 * window is opened and closed from the migrator's own events.
 */
final class AuditServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services and make every PostgreSQL connection a guarded one.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ActorContext::class, CurrentActorContext::class);
        $this->app->singleton(MigrationWindow::class);
        $this->app->singleton(StatementClassifier::class);
        $this->app->singleton(AuditFingerprinter::class);
        $this->app->singleton(AuditPath::class);
        $this->app->singleton(AuditChainWriter::class);

        Connection::resolverFor('pgsql', function (\PDO|\Closure $pdo, string $database, string $prefix, array $config): AuditedConnection {
            /** @var array<string, mixed> $config */
            return new AuditedConnection(
                $pdo,
                $database,
                $prefix,
                $config,
                new WriteGuard($this->app->make(StatementClassifier::class), $this->app->make(MigrationWindow::class)),
                fn (): RecordServices => new RecordServices(
                    $this->app->make(AuditPath::class),
                    $this->app->make(AuditChainWriter::class),
                    $this->app->make(PublicIdGenerator::class),
                ),
            );
        });
    }

    /**
     * Open the migration window while the migrator runs.
     */
    public function boot(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        Event::listen([MigrationsStarted::class, MigrationStarted::class], static function () use ($window): void {
            $window->open();
        });
        Event::listen([MigrationsEnded::class, CommandFinished::class], static function () use ($window): void {
            $window->close();
        });
    }
}
