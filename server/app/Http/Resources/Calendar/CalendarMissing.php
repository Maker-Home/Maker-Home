<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Contract\MayBeLeftOut;

/**
 * What keeps the caller from registering for an event now (docs/design.md EVT-3, EVT-12, AGR-4): the code
 * and the words registering would refuse with at this moment, the same words, so a screen never promises
 * what registering then refuses. Where what is missing is an agreement to sign, it also names that
 * agreement by its key and the number of its current version, so a screen offers it without reading the
 * words.
 */
final readonly class CalendarMissing
{
    /**
     * @param  RefusalCode  $code  The code registering would refuse with now.
     * @param  string  $words  What is missing and how to get it, in plain words.
     * @param  ?string  $agreementKey  The key of the agreement to sign; left out where what is missing is not an agreement.
     * @param  ?int  $agreementVersionNumber  The number of that agreement's current version, the one signed; left out where what is missing is not an agreement.
     */
    public function __construct(
        public RefusalCode $code,
        public string $words,
        #[MayBeLeftOut] public ?string $agreementKey = null,
        #[MayBeLeftOut] public ?int $agreementVersionNumber = null,
    ) {}
}
