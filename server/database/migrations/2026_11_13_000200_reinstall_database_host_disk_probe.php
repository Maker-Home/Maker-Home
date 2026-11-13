<?php

/*
 * Installs the disk probe again, as App\Support\Database\DatabaseHostDiskProbe now writes it, on a
 * database that installed an earlier one. The earlier probe reused a table of a fixed name that the
 * caller could make first, with triggers that then ran as the probe's superuser owner; this one drops
 * such a table unwritten and makes its own. As when the probe was first installed, only a superuser can
 * do it. On any other account, a database with no probe is left as it is (the disk shows as unknown, as
 * before); but one that holds the earlier probe stops the upgrade here, naming the statements a superuser
 * runs by hand, so the upgrade never passes over a probe that runs a caller's triggers as its owner.
 */

declare(strict_types=1);

use App\Services\Database\DiskProbeInstaller;
use App\Support\Database\DatabaseHostDiskProbe;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Install the probe again when this account may; otherwise refuse to pass over an earlier one.
     *
     * @throws RuntimeException When the account is not a superuser and the earlier probe is installed.
     */
    public function up(): void
    {
        $installer = app(DiskProbeInstaller::class);
        if ($installer->install() || ! $installer->installedProbeIsStale()) {
            return;
        }

        throw new RuntimeException(
            'The database holds an earlier disk probe ('.DatabaseHostDiskProbe::FUNCTION_NAME.'), which runs a caller\'s triggers as its owner, '
            .'and this account is not a superuser, so it cannot be replaced here. A superuser runs the statements of '
            .DatabaseHostDiskProbe::class.'::installStatements() on this database, then runs mh db upgrade again.',
        );
    }
};
