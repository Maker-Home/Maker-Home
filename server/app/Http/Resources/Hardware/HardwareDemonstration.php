<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Hardware\Demonstration;

/**
 * The demonstration a piece of hardware is in (docs/design.md R576, D240): its name and when it ends by
 * itself. The server keeps the name and does not know what it stands for; the hardware plays it by
 * itself and shows that it is a demonstration. While it lasts, every access check from its key is
 * refused with the reason `keyInDemonstration`.
 */
final readonly class HardwareDemonstration
{
    /**
     * @param  string  $name  The name of the demonstration to play: a letter followed by letters and digits, at most 32 of them. The server keeps any name of that shape and does not know what it stands for.
     * @param  \DateTimeInterface  $endsAt  When it ends by itself, later than now. From then on the hardware is in none, with nothing more said.
     */
    public function __construct(
        public string $name,
        public \DateTimeInterface $endsAt,
    ) {}

    /**
     * The answer for a demonstration; null for none.
     *
     * @param  ?Demonstration  $demonstration  The demonstration that lasts now; null for none.
     */
    public static function of(?Demonstration $demonstration): ?self
    {
        return $demonstration === null ? null : new self($demonstration->name, $demonstration->endsAt);
    }
}
