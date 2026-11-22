<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Services\Hardware\HardwareHealth;

/**
 * One fault a piece of hardware reports about one of its parts (docs/design.md HW-15, R520): a short code,
 * the part, and one line of text a person reads. It is text the hardware chose, kept and shown as text and
 * never as markup, and held to the check for card numbers before it is kept ({@see HardwareHealth}).
 */
final readonly class ReportedFault
{
    /** The most characters a code or a part has. */
    public const int NAME_LENGTH = 64;

    /** The most characters a fault's text has: one line. */
    public const int TEXT_LENGTH = 500;

    /**
     * @param  string  $code  What is wrong, a short code of the hardware's own, such as updateFailed.
     * @param  string  $part  The part it is wrong with, such as latch, a scanner's name or update.
     * @param  string  $text  One line that says it, for a person.
     */
    public function __construct(
        public string $code,
        public string $part,
        public string $text,
    ) {}
}
