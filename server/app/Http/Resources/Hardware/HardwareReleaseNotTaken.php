<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * An order for a piece of hardware to run a release that ended by its 24 hours with the piece stating
 * another version (docs/design.md HW-15): the release's version, exactly as it was uploaded, when the order
 * was made, and the last fault of the update the piece reported while it stood.
 */
final readonly class HardwareReleaseNotTaken
{
    /**
     * @param  string  $version  The release's version, exactly as it was uploaded: numbers with dots, such as 0.4.0.
     * @param  \DateTimeInterface  $orderedAt  When the order was made.
     * @param  ?string  $fault  The text of the last fault of the part update the piece reported while the order stood, one line for a person; null where it reported none.
     */
    public function __construct(
        public string $version,
        public \DateTimeInterface $orderedAt,
        public ?string $fault,
    ) {}
}
