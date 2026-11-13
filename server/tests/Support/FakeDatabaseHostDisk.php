<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\DatabaseHostDisk;
use App\Support\Database\DiskMeasurement;

/**
 * A database host whose free disk the test sets: a number of bytes, or unknown.
 */
final class FakeDatabaseHostDisk implements DatabaseHostDisk
{
    /**
     * @param  ?int  $freeBytes  The free bytes it reports; null for a disk that cannot be measured.
     */
    public function __construct(public ?int $freeBytes) {}

    /**
     * Report what the test set.
     */
    #[\Override]
    public function measure(): DiskMeasurement
    {
        return $this->freeBytes === null
            ? DiskMeasurement::unknown('the fake disk was set to unknown.')
            : DiskMeasurement::measured($this->freeBytes, 'the fake disk');
    }
}
