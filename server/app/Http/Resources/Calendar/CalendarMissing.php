<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Catalogue\RefusalCode;

/**
 * What keeps the caller from registering for an event now (docs/design.md EVT-12): the code and the words
 * registering would refuse with at this moment, the same words, so a screen never promises what
 * registering then refuses.
 */
final readonly class CalendarMissing
{
    /**
     * @param  RefusalCode  $code  The code registering would refuse with now.
     * @param  string  $words  What is missing and how to get it, in plain words.
     */
    public function __construct(
        public RefusalCode $code,
        public string $words,
    ) {}
}
