<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Support\Contract\Example;

/**
 * A category or a program a session names, as the API gives it beside the session
 * (EVT-1, EVT-29): its id and the name the organization gave it.
 */
#[Example(['id' => 'Jx4pS9mC', 'name' => 'CNC router basics'])]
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
