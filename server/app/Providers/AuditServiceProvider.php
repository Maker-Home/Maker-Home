<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Front\SystemHostDetails;
use App\Contracts\Activity\ActivitySource;
use App\Contracts\ActorContext;
use App\Contracts\OperatorDetails;
use App\Contracts\People\PersonRepository;
use App\Enums\Activity\ActivityType;
use App\Services\Activity\ActivitySources;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditChainWriter;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\AuditFingerprinter;
use App\Services\Audit\AuditPath;
use App\Services\Audit\AuditReader;
use App\Services\Audit\AuditRecordNames;
use App\Services\Audit\AuditSensitiveValueSecrets;
use App\Services\Audit\AuditTrailColumns;
use App\Services\Audit\ChangeActivitySource;
use App\Services\Audit\ChangedRecordsDispatcher;
use App\Services\Audit\CommandLineActors;
use App\Services\Audit\CurrentActorContext;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\RequestAuthorization;
use App\Services\Audit\StatementClassifier;
use App\Services\Audit\SystemOperatorDetails;
use App\Services\Audit\WorkingStore;
use App\Services\Audit\WriteGuard;
use App\Support\Audit\ChangedRecordsListeners;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonRecordReferences;
use App\Support\Audit\RecordServices;
use App\Support\PublicIdGenerator;
use App\Support\Settings\ReencryptableStores;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The audit part: the one path a record is written by, the guard that makes it the only one, the actor
 * context and the command line's actors, the working store, the trail's reader and verifier, and the
 * types of record whose kept-apart values are a person's and the names the trail gives records, which each
 * part registers its own models with,
 * the listeners told at each commit which records changed, the change lines of a person's activity, and the kept-apart values as a store `mh oneoff reencrypt-secrets` encrypts again (docs/design.md
 * AUD-1, AUD-6, AUD-7, AUD-9, D154, OPS-31, SEC-64).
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
        $this->app->singleton(RequestAuthorization::class);
        $this->app->singleton(AuditChainWriter::class);
        $this->app->singleton(AuditTrailColumns::class);
        $this->app->singleton(PersonFieldRecords::class);
        $this->app->singleton(PersonRecordReferences::class);
        $this->app->singleton(ChangedRecordsListeners::class);
        $this->app->singleton(ChangedRecordsDispatcher::class);
        $this->app->singleton(OperatorDetails::class, function (): SystemOperatorDetails {
            $host = config('app.operator.host');
            $account = config('app.operator.account');

            return new SystemOperatorDetails(
                config('app.operator.in_server_container') === true,
                is_string($host) ? $host : null,
                is_string($account) ? $account : null,
                new SystemHostDetails([]),
            );
        });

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
                    $this->app->make(ChangedRecordsDispatcher::class),
                ),
            );
        });
        $this->app->singleton(AuditChainVerifier::class);
        $this->app->singleton(AuditReader::class);
        $this->app->singleton(AuditRecordNames::class);
        $this->app->singleton(AuditSensitiveValueSecrets::class);
        $this->app->singleton(ChangeActivitySource::class);
        $this->app->singleton(CommandLineActors::class, static fn (Application $app): CommandLineActors => new CommandLineActors(
            $app->make(OperatorDetails::class),
            static fn (): ContextRepository => $app->make(ContextRepository::class),
        ));
        $this->app->singleton(RecordServices::class);
        $this->app->singleton(WorkingStore::class);
    }

    /**
     * Open the migration window while the migrator runs, register the kept-apart values as a
     * re-encryptable store, and add the activity source of the changes to a person's record, which asks
     * the caller of the request it is asked in.
     */
    public function boot(): void
    {
        $this->app->make(ActivitySources::class)->add(ActivityType::Change, fn (): ActivitySource => new ChangeActivitySource(
            $this->app->make(ConnectionResolverInterface::class),
            $this->app->make(PersonRepository::class),
        ));

        // Once every part has booted, so the settings' own store stays the first the command walks.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('auditSensitiveValues', fn (): AuditSensitiveValueSecrets => $this->app->make(AuditSensitiveValueSecrets::class));
        });

        $window = $this->app->make(MigrationWindow::class);
        Event::listen([MigrationsStarted::class, MigrationStarted::class], static function () use ($window): void {
            $window->open();
        });
        Event::listen([MigrationsEnded::class, CommandFinished::class], static function () use ($window): void {
            $window->close();
        });
    }
}
