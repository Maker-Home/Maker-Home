<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * What the events part knows of one of the organization's categories of session (docs/design.md EVT-29):
 * its name and whether it is retired. A retired category stays on the sessions that name it and is
 * offered to no new session.
 */
final readonly class CategoryDetails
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
