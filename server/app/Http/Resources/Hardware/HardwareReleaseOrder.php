<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Contract\Example;

/**
 * An order for a piece of hardware to run a release (HW-15): the release's version, exactly
 * as it was uploaded, and when the order was made. A piece that reads it in its own state read fetches the
 * program and its signed statement at that version.
 */
#[Example(['version' => '0.4.0', 'orderedAt' => '2030-05-04T18:30:00Z'])]
final readonly class HardwareReleaseOrder
{
    /**
     * @param  string  $version  The release's version, exactly as it was uploaded: numbers with dots, such as 0.4.0.
     * @param  \DateTimeInterface  $orderedAt  When the order was made.
     */
    public function __construct(
        public string $version,
        public \DateTimeInterface $orderedAt,
    ) {}
}
