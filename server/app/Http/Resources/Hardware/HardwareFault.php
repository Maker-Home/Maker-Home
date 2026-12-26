<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Contract\Example;
use App\Support\Hardware\ReportedFault;

/**
 * One fault a piece of hardware reported about one of its parts (HW-15, HW-7), as it sent
 * it: text the hardware chose, to be shown as text and never as markup.
 */
#[Example(['code' => 'scannerOffline', 'part' => 'frontScanner', 'text' => 'The front scanner stopped answering.'])]
final readonly class HardwareFault
{
    /**
     * @param  string  $code  What is wrong, a short code of the hardware's own: a letter, then letters and digits, such as updateFailed.
     * @param  string  $part  The part it is wrong with, such as latch, a scanner's name or update; `withheld` where the part it sent held what could be a card number.
     * @param  string  $text  One line that says it, for a person; a fixed sentence in place of words that held what could be a card number.
     */
    public function __construct(
        public string $code,
        public string $part,
        public string $text,
    ) {}

    /**
     * The answer for a fault as it is kept.
     */
    public static function of(ReportedFault $fault): self
    {
        return new self($fault->code, $fault->part, $fault->text);
    }
}
