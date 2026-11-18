<?php

declare(strict_types=1);

namespace App\Http\Resources\EventChangeRequests;

use App\Support\PublicId;

/**
 * The class a request to move or cancel it is about, as the request names it (docs/design.md EVT-11): its
 * id and its title, a class's from its course.
 */
final readonly class EventChangeRequestEvent
{
    /**
     * @param  PublicId  $id  The class's id.
     * @param  string  $title  What it is called.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
    ) {}
}
