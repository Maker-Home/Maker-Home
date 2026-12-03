<?php

declare(strict_types=1);

namespace App\Support\Queues;

/**
 * What an item of the queue of expired items is about (docs/design.md SVC-15, QUE-3): the unit still to be
 * cleared, where it is, and the day it was to be cleared by. Computed when the item is read.
 */
final readonly class UnitToClearFacts
{
    /**
     * @param  string  $unitNumber  The unit's number.
     * @param  string  $location  Where it is.
     * @param  string  $clearBy  The day it was to be cleared by, `Y-m-d`.
     */
    public function __construct(
        public string $unitNumber,
        public string $location,
        public string $clearBy,
    ) {}
}
