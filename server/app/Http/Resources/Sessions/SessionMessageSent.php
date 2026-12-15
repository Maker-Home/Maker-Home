<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

/**
 * What Message the class did (docs/design.md EVT-11): how many people it told. It names nobody.
 */
final readonly class SessionMessageSent
{
    /**
     * @param  int  $peopleTold  How many people it tells on the channels they chose: each person registered and, while they are under 18, each of their guardians, each counted once, the sender left out.
     */
    public function __construct(
        public int $peopleTold,
    ) {}
}
