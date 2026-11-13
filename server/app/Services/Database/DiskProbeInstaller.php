<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Services\Audit\MigrationWindow;
use App\Support\Database\DatabaseHostDiskProbe;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Installs and removes the probe through which the database host reports its free disk
 * ({@see DatabaseHostDiskProbe}): the one place both are done, for the migration that adds it, for a base
 * file just loaded, and for `mh db release`, which leaves it out of the base file.
 *
 * Only a superuser can install it, so nothing is done for any other account and the disk shows as
 * unknown until a superuser installs it by hand. Both run as a migration's own work, so the write guard
 * lets their schema statements through ({@see MigrationWindow}).
 */
final readonly class DiskProbeInstaller
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  MigrationWindow  $migrations  Opened for the schema statements.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MigrationWindow $migrations,
    ) {}

    /**
     * Whether the account this process connects as is a superuser, and so may install the probe.
     */
    public function accountIsSuperuser(): bool
    {
        $account = $this->connections->connection()->selectOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user');

        return is_object($account) && ($account->rolsuper ?? false) === true;
    }

    /**
     * Install the probe, closed to everyone but its owner, when this account may.
     *
     * @return bool Whether it was installed; false when the account is not a superuser.
     */
    public function install(): bool
    {
        if (! $this->accountIsSuperuser()) {
            return false;
        }
        $connection = $this->connections->connection();
        $this->migrations->during(static function () use ($connection): void {
            foreach (DatabaseHostDiskProbe::installStatements() as $statement) {
                $connection->unprepared($statement);
            }
        });

        return true;
    }

    /**
     * Whether a probe is installed whose body is not the one {@see DatabaseHostDiskProbe} writes now.
     *
     * @return bool False when none is installed, or the installed one is current.
     */
    public function installedProbeIsStale(): bool
    {
        $installed = $this->connections->connection()->selectOne(
            'SELECT prosrc FROM pg_proc WHERE proname = ? AND pronargs = 0 AND pronamespace = (SELECT oid FROM pg_namespace WHERE nspname = current_schema())',
            [DatabaseHostDiskProbe::FUNCTION_NAME],
        );

        return is_object($installed) && ($installed->prosrc ?? null) !== DatabaseHostDiskProbe::body();
    }

    /**
     * Remove the probe, when it is there.
     */
    public function remove(): void
    {
        $connection = $this->connections->connection();
        $this->migrations->during(static fn (): bool => $connection->unprepared(DatabaseHostDiskProbe::removeStatement()));
    }
}
