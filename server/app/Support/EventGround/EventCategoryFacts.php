<?php

declare(strict_types=1);

namespace App\Support\EventGround;

/**
 * What the events part knows of one of the organization's categories of event (docs/design.md EVT-29):
 * its name and whether it is retired. A retired category stays on the events that name it and is
 * offered to no new event.
 */
final readonly class EventCategoryFacts
{
    /**
     * @param  int  $key  The category's row key, which never leaves the server.
     * @param  string  $id  The category's public id.
     * @param  string  $name  The category's name.
     * @param  bool  $retired  Whether the category is retired.
     */
    public function __construct(
        public int $key,
        public string $id,
        public string $name,
        public bool $retired,
    ) {}
}
