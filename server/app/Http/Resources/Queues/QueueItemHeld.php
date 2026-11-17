<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Queues\HeldType;
use App\Support\Queues\HeldCount;

/**
 * How many things of one type a leaving person still holds, as the API gives it on an item of the
 * Leaving queue (docs/design.md MEM-19): two units, one registration.
 */
final readonly class QueueItemHeld
{
    /**
     * @param  HeldType  $type  What type of thing.
     * @param  int  $count  How many, at least 1.
     */
    public function __construct(
        public HeldType $type,
        public int $count,
    ) {}

    /**
     * The answer for one type of thing held.
     *
     * @param  HeldCount  $count  What the part reported.
     */
    public static function of(HeldCount $count): self
    {
        return new self($count->type, $count->count);
    }
}
