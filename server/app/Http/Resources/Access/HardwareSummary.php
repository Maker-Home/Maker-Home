<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Models\Hardware\Hardware;
use App\Support\PublicId;

/**
 * A piece of hardware named in another record's answer (docs/design.md D38, ACC-13), as the hardware
 * whose key asked for an access check: its id and its name together.
 */
final readonly class HardwareSummary
{
    /**
     * @param  PublicId  $id  The piece's id.
     * @param  string  $name  What it is called.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The summary of a piece of hardware.
     *
     * @param  Hardware  $hardware  The piece, saved.
     */
    public static function of(Hardware $hardware): self
    {
        return new self($hardware->publicId(), $hardware->name);
    }
}
