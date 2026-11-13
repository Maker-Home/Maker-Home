<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Database\DiskMeasurement;

/**
 * The free disk of the host the database runs on, as that host itself reports it.
 *
 * The server's PHP may run on another machine, so its own view of a disk measures the wrong one, and
 * free space is never estimated from table sizes, which miss everything else on the disk. When it cannot
 * be measured the answer says so and why; it never guesses.
 */
interface DatabaseHostDisk
{
    /**
     * Measure the free space on the filesystem that holds the database's data now.
     */
    public function measure(): DiskMeasurement;
}
