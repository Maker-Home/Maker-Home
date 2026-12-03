<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Format;
use App\Support\Queues\UnitToClearFacts;

/**
 * The unit an item of the queue of expired items is about, as the API gives it (docs/design.md SVC-15,
 * QUE-3): its number, where it is, and the day it was to be cleared by.
 */
final readonly class QueueItemUnitToClear
{
    /**
     * @param  string  $unitNumber  The unit's number.
     * @param  string  $location  Where it is.
     * @param  string  $clearBy  The day it was to be cleared by.
     */
    public function __construct(
        public string $unitNumber,
        public string $location,
        #[Format(StringFormat::Date)] public string $clearBy,
    ) {}

    /**
     * The answer for the unit.
     *
     * @param  UnitToClearFacts  $facts  What the queue found.
     */
    public static function of(UnitToClearFacts $facts): self
    {
        return new self($facts->unitNumber, $facts->location, $facts->clearBy);
    }
}
