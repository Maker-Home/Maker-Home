<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * The disk guard's answer for one run of a migration's deferred steps.
 */
final readonly class DiskCheck
{
    /**
     * @param  bool  $allowed  Whether the steps may run.
     * @param  string  $reason  Why, with the figures, for the record and the person.
     * @param  ?int  $freeAboveMargin  Free bytes above the standing margin; null when unknown.
     * @param  ?int  $neededBytes  The largest figure the steps declare; null when one cannot be read.
     */
    public function __construct(
        public bool $allowed,
        public string $reason,
        public ?int $freeAboveMargin,
        public ?int $neededBytes,
    ) {}
}
