<?php

declare(strict_types=1);

namespace App\Listeners\Database;

use App\Services\Database\DiskProbeInstaller;
use Illuminate\Database\Events\SchemaLoaded;

/**
 * When Laravel has loaded a base file into an empty database, installs the disk probe there, closed to
 * everyone but its owner. `mh db release` leaves the probe out of the base file, since a base file is
 * loaded with no owners and no privileges and would make it executable by everyone.
 */
final readonly class InstallDiskProbe
{
    /**
     * @param  DiskProbeInstaller  $installer  Installs the probe.
     */
    public function __construct(private DiskProbeInstaller $installer) {}

    /**
     * Install the probe in the database the base file was loaded into.
     *
     * @param  SchemaLoaded  $event  Laravel's event.
     */
    public function handle(SchemaLoaded $event): void
    {
        $this->installer->install();
    }
}
