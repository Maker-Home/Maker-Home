<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * One door that a session keeps unlocked by itself, with how long (EVT-39): what was set, and
 * not whether it is unlocked now, which is the access decision's.
 */
#[Example(['unlockSeconds' => 600])]
final readonly class SessionAccessUnlock
{
    /**
     * @param  Reference  $area  The area whose door stays unlocked, one of the areas the session opens.
     * @param  int  $unlockSeconds  How long the door stays unlocked by itself, in seconds, from the opening of the window before the session; at least 60.
     */
    public function __construct(
        #[References('area')] public Reference $area,
        public int $unlockSeconds,
    ) {}
}
