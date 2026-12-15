<?php

declare(strict_types=1);

namespace App\Support\Memberships;

/**
 * One paid span as standing reads it (docs/design.md MEM-6, MEM-24): its first day and its last paid day, each
 * `Y-m-d`, and whether it is a first term that waits for a program, which covers no day until it starts.
 */
final readonly class PaidSpan
{
    /**
     * @param  string  $startsOn  The first day it covers.
     * @param  ?string  $paidThrough  The last day it covers; null for one without charge that has no end, and for a first term that waits.
     * @param  bool  $waits  Whether it is a paid first term whose days wait for a program: recorded by its payment with no last day and never corrected (MEM-24).
     */
    public function __construct(
        public string $startsOn,
        public ?string $paidThrough,
        public bool $waits = false,
    ) {}

    /**
     * Whether it covers a day: a first term that waits covers none, so its membership stands pending until the
     * term starts (MEM-24).
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function covers(string $day): bool
    {
        return ! $this->waits && $this->startsOn <= $day && ($this->paidThrough === null || $day <= $this->paidThrough);
    }
}
