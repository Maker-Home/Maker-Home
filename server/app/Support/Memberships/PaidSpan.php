<?php

declare(strict_types=1);

namespace App\Support\Memberships;

/**
 * One paid span as standing reads it (docs/design.md MEM-6): its first day and its last paid day, each
 * `Y-m-d`.
 */
final readonly class PaidSpan
{
    /**
     * @param  string  $startsOn  The first day it covers.
     * @param  ?string  $paidThrough  The last day it covers; null for one without charge that has no end.
     */
    public function __construct(
        public string $startsOn,
        public ?string $paidThrough,
    ) {}

    /**
     * Whether it covers a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function covers(string $day): bool
    {
        return $this->startsOn <= $day && ($this->paidThrough === null || $day <= $this->paidThrough);
    }
}
