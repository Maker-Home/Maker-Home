<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Support\Contract\Example;

/**
 * What Message the class did (EVT-11): how many people it told. It names nobody.
 */
#[Example(['peopleTold' => 7])]
final readonly class SessionMessageSent
{
    /**
     * @param  int  $peopleTold  How many people it tells on the channels they chose: each person registered and, while they are under 18, each of their guardians, each counted once, the sender left out.
     */
    public function __construct(
        public int $peopleTold,
    ) {}
}
