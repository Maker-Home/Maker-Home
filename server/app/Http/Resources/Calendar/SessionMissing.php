<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Contract\Example;

/**
 * What keeps the caller from registering for a session now (EVT-3, EVT-12, AGR-4): the code
 * and the words registering would refuse with at this moment, the same words, so a screen never promises
 * what registering then refuses. An agreement still to sign is never missing: it is named apart
 * ({@see SessionToSign}).
 */
#[Example(['code' => 'membershipNeeded', 'words' => 'This class is for members. Join to register.'])]
final readonly class SessionMissing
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
