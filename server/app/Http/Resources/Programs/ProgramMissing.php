<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Enums\Catalogue\RefusalCode;

/**
 * What keeps the caller from asking for a program to be scheduled now (docs/design.md EVT-17): the code and
 * the words asking would refuse with at this moment, the same words, shaped as what keeps a person from
 * registering for a session is.
 */
final readonly class ProgramMissing
{
    /**
     * @param  RefusalCode  $code  The code asking would refuse with now.
     * @param  string  $words  What keeps them from asking, in plain words.
     */
    public function __construct(
        public RefusalCode $code,
        public string $words,
    ) {}
}
