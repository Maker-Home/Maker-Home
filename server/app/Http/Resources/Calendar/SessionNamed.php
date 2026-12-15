<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * A category or a program a session names, as the API gives it beside the session (docs/design.md
 * EVT-1, EVT-29): its id and the name the organization gave it.
 */
final readonly class SessionNamed
{
    /**
     * @param  string  $id  Its id.
     * @param  string  $name  What the organization calls it.
     */
    public function __construct(
        public string $id,
        public string $name,
    ) {}
}
