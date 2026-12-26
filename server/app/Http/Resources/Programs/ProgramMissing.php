<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Contract\Example;

/**
 * What keeps the caller from asking for a program to be scheduled now (EVT-17): the code and
 * the words asking would refuse with at this moment, the same words, shaped as what keeps a person from
 * registering for a session is.
 */
#[Example(['code' => 'membershipNeeded', 'words' => 'Only members ask for a class to be scheduled. Join to ask for this one.'])]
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
